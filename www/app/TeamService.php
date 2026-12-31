<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class TeamService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function all(bool $includeInactive = false): array
    {
        return $this->pdo->query(
            'SELECT id, name, is_active FROM teams'
            . ($includeInactive ? '' : ' WHERE is_active = 1') . ' ORDER BY sort_order, id'
        )->fetchAll();
    }

    public function managementOverview(): array
    {
        return $this->pdo->query(
            'SELECT id, name, is_active, spielplus_matches, official_referee FROM teams ORDER BY sort_order, id'
        )->fetchAll();
    }

    public function forUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.name, t.is_active FROM teams t JOIN user_teams ut ON ut.team_id = t.id
             WHERE ut.user_id = ? ORDER BY t.sort_order, t.id'
        );
        $statement->execute([$userId]);
        return $statement->fetchAll();
    }

    public function assignments(): array
    {
        return $this->pdo->query(
            'SELECT ut.team_id, u.id, u.name, u.username FROM user_teams ut
             JOIN users u ON u.id = ut.user_id ORDER BY u.name, u.id'
        )->fetchAll();
    }

    public function users(): array
    {
        return $this->pdo->query('SELECT id, name, username FROM users ORDER BY name, id')->fetchAll();
    }

    public function save(
        ?int $id, string $name, bool $active, ?array $userIds,
        bool $spielplusMatches = false, bool $officialReferee = false
    ): int
    {
        $userIds = $userIds === null ? null : $this->validateIds($userIds);
        return $this->teamTransaction(function () use ($id, $name, $active, $userIds, $spielplusMatches, $officialReferee): int {
            $id = $this->saveTeam($id, $name, $active, $spielplusMatches, $officialReferee);
            if ($userIds !== null) {
                $this->replaceTeamUsers($id, $userIds);
            }
            return $id;
        });
    }

    public function saveTable(array $teams): void
    {
        $this->teamTransaction(function () use ($teams): void {
            foreach ($teams as $team) {
                $this->saveTeam(
                    $team['id'], $team['name'], $team['is_active'],
                    $team['spielplus_matches'], $team['official_referee']
                );
            }
        });
    }

    private function saveTeam(?int $id, string $name, bool $active, bool $spielplusMatches, bool $officialReferee): int
    {
        $name = AuthService::validateOptionalTeamName($name);
        if ($name === null) {
            throw new RuntimeException('Bitte gib einen Mannschaftsnamen ein.');
        }
        if ($id === null) {
            $nextOrder = (int) $this->pdo->query('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM teams')->fetchColumn();
            $statement = $this->pdo->prepare(
                'INSERT INTO teams (name, is_active, sort_order, spielplus_matches, official_referee)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $statement->execute([$name, (int) $active, $nextOrder, (int) $spielplusMatches, (int) $officialReferee]);
            return (int) $this->pdo->lastInsertId();
        }
        $statement = $this->pdo->prepare('SELECT id FROM teams WHERE id = ? FOR UPDATE');
        $statement->execute([$id]);
        if ($statement->fetchColumn() === false) {
            throw new RuntimeException('Die Mannschaft wurde nicht gefunden.');
        }
        $this->pdo->prepare(
            'UPDATE teams SET name = ?, is_active = ?, spielplus_matches = ?, official_referee = ? WHERE id = ?'
        )->execute([$name, (int) $active, (int) $spielplusMatches, (int) $officialReferee, $id]);
        return $id;
    }

    private function teamTransaction(callable $operation): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new RuntimeException('Eine Mannschaft mit diesem Namen existiert bereits.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function setActive(int $id, bool $active): void
    {
        $statement = $this->pdo->prepare('UPDATE teams SET is_active = ? WHERE id = ?');
        $statement->execute([(int) $active, $id]);
        if ($statement->rowCount() === 0) {
            $check = $this->pdo->prepare('SELECT 1 FROM teams WHERE id = ?');
            $check->execute([$id]);
            if ($check->fetchColumn() === false) {
                throw new RuntimeException('Die Mannschaft wurde nicht gefunden.');
            }
        }
    }

    public function reorder(array $orderedIds): void
    {
        $orderedIds = array_map(static function ($id): int {
            $validatedId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validatedId === false) {
                throw new RuntimeException('Die Mannschaftsreihenfolge ist ungültig.');
            }

            return $validatedId;
        }, $orderedIds);
        if ($orderedIds === [] || count($orderedIds) !== count(array_unique($orderedIds))) {
            throw new RuntimeException('Die Mannschaftsreihenfolge ist ungültig.');
        }

        $this->pdo->beginTransaction();
        try {
            $current = $this->pdo->query('SELECT id FROM teams ORDER BY id FOR UPDATE');
            $currentIds = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
            $expectedIds = $orderedIds;
            sort($currentIds);
            sort($expectedIds);
            if ($currentIds !== $expectedIds) {
                throw new RuntimeException('Die Mannschaftsliste wurde geändert. Lade die Seite neu und versuche es erneut.');
            }

            $update = $this->pdo->prepare('UPDATE teams SET sort_order = ? WHERE id = ?');
            foreach ($orderedIds as $sortOrder => $teamId) {
                $update->execute([$sortOrder, $teamId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $id): void
    {
        $statement = $this->pdo->prepare('DELETE FROM teams WHERE id = ?');
        $statement->execute([$id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Die Mannschaft wurde nicht gefunden.');
        }
    }

    public function setUserTeams(int $userId, array $teamIds): void
    {
        $teamIds = $this->validateIds($teamIds);
        $this->assertExisting('teams', $teamIds);
        $this->pdo->prepare('DELETE FROM user_teams WHERE user_id = ?')->execute([$userId]);
        $insert = $this->pdo->prepare('INSERT INTO user_teams (user_id, team_id) VALUES (?, ?)');
        foreach ($teamIds as $teamId) {
            $insert->execute([$userId, $teamId]);
        }
    }

    public function setTeamUsers(int $teamId, array $userIds): void
    {
        $userIds = $this->validateIds($userIds);
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT id FROM teams WHERE id = ? FOR UPDATE');
            $statement->execute([$teamId]);
            if ($statement->fetchColumn() === false) {
                throw new RuntimeException('Die Mannschaft wurde nicht gefunden.');
            }
            $this->replaceTeamUsers($teamId, $userIds);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function replaceTeamUsers(int $teamId, array $userIds): void
    {
        $this->assertExisting('users', $userIds);
        $this->pdo->prepare('DELETE FROM user_teams WHERE team_id = ?')->execute([$teamId]);
        $insert = $this->pdo->prepare('INSERT INTO user_teams (user_id, team_id) VALUES (?, ?)');
        foreach ($userIds as $userId) {
            $insert->execute([$userId, $teamId]);
        }
    }

    public function setRegistrationTeams(int $requestId, array $teamIds): void
    {
        $teamIds = $this->validateIds($teamIds);
        $this->assertExisting('teams', $teamIds);
        $insert = $this->pdo->prepare('INSERT INTO registration_request_teams (request_id, team_id) VALUES (?, ?)');
        foreach ($teamIds as $teamId) {
            $insert->execute([$requestId, $teamId]);
        }
    }

    private function validateIds(array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || (int) $id < 1) {
                throw new RuntimeException('Die Zuordnung ist ungültig.');
            }
            $result[(int) $id] = (int) $id;
        }
        return array_values($result);
    }

    private function assertExisting(string $table, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $statement->execute($ids);
        if ((int) $statement->fetchColumn() !== count($ids)) {
            throw new RuntimeException('Eine gewählte Zuordnung existiert nicht mehr.');
        }
    }
}
