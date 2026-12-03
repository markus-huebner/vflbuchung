<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class ResourceService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function all(bool $includeInactive = false): array
    {
        $sql = 'SELECT r.id, rc.code AS type, rc.name AS category_name, r.category_id, r.name, r.is_active, r.is_standard_cabin
                FROM resources r
                JOIN resource_categories rc ON rc.id = r.category_id';
        $sql .= ' WHERE r.is_booking_cabin = 0 AND r.is_booking_pitch = 0';
        if (!$includeInactive) {
            $sql .= ' AND r.is_active = 1';
        }
        $sql .= ' ORDER BY rc.sort_order, r.sort_order, r.name';

        return $this->pdo->query($sql)->fetchAll();
    }

    public function categories(): array
    {
        return $this->pdo->query(
            'SELECT id, code, name FROM resource_categories ORDER BY sort_order, name'
        )->fetchAll();
    }

    public function save(string $type, string $name, ?int $id = null, ?bool $standardCabin = null): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new RuntimeException('Der Ressourcenname muss zwischen 1 und 120 Zeichen lang sein.');
        }

        if ($id === null) {
            $categoryId = $this->categoryId($type);
            $nextOrder = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM resources WHERE category_id = :category_id'
            );
            $nextOrder->execute(['category_id' => $categoryId]);
            if ($type === 'cabin' || $type === 'pitch') {
                $bookingFlag = $type === 'cabin' ? 'is_booking_cabin' : 'is_booking_pitch';
                $promote = $this->pdo->prepare(
                    "UPDATE resources SET {$bookingFlag} = 0, sort_order = :sort_order, is_standard_cabin = :is_standard_cabin
                     WHERE category_id = :category_id AND name = :name AND {$bookingFlag} = 1"
                );
                $promote->execute([
                    'category_id' => $categoryId,
                    'sort_order' => $nextOrder->fetchColumn(),
                    'name' => $name,
                    'is_standard_cabin' => ($standardCabin ?? true) ? 1 : 0,
                ]);
                if ($promote->rowCount() > 0) {
                    return;
                }
                $nextOrder->execute(['category_id' => $categoryId]);
            }
            $statement = $this->pdo->prepare(
                'INSERT INTO resources (category_id, sort_order, name, is_standard_cabin)
                 VALUES (:category_id, :sort_order, :name, :is_standard_cabin)'
            );
            $statement->execute([
                'category_id' => $categoryId,
                'sort_order' => $nextOrder->fetchColumn(),
                'name' => $name,
                'is_standard_cabin' => ($standardCabin ?? true) ? 1 : 0,
            ]);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $category = $this->pdo->prepare('SELECT category_id FROM resources WHERE id = :id');
            $category->execute(['id' => $id]);
            $categoryId = $category->fetchColumn();
            if ($categoryId === false) {
                throw new RuntimeException('Die Ressource wurde nicht gefunden.');
            }
            $this->pdo->prepare('SELECT id FROM resource_categories WHERE id = :id FOR UPDATE')
                ->execute(['id' => $categoryId]);
            $existing = $this->pdo->prepare(
                'SELECT r.id, rc.code AS type, r.is_booking_cabin, r.is_booking_pitch
                 FROM resources r
                 JOIN resource_categories rc ON rc.id = r.category_id
                 WHERE r.category_id = :category_id AND (r.id = :id OR r.name = :name)
                 ORDER BY r.id
                 FOR UPDATE'
            );
            $existing->execute(['category_id' => $categoryId, 'id' => $id, 'name' => $name]);
            $resource = null;
            $sameName = null;
            foreach ($existing->fetchAll() as $row) {
                if ((int) $row['id'] === $id) {
                    $resource = $row;
                } else {
                    $sameName = $row;
                }
            }
            if ($resource === null) {
                throw new RuntimeException('Die Ressource wurde nicht gefunden.');
            }

            if ($type !== '' && $resource['type'] !== $type) {
                throw new RuntimeException('Die Kategorie einer Ressource kann nach dem Anlegen nicht mehr geändert werden.');
            }

            if ($sameName !== null) {
                $isCustom = $resource['type'] === 'cabin' && (bool) $sameName['is_booking_cabin']
                    || $resource['type'] === 'pitch' && (bool) $sameName['is_booking_pitch'];
                if (!$isCustom) {
                    throw new RuntimeException('Eine Ressource mit diesem Namen ist in dieser Kategorie bereits vorhanden.');
                }
                $customId = (int) $sameName['id'];
                foreach ([
                    ['booking_cabin_assignments', 'cabin_id'],
                    ['booking_resource_assignments', 'resource_id'],
                ] as [$table, $column]) {
                    $overlap = $this->pdo->prepare(
                        "SELECT 1 FROM {$table} original
                         JOIN {$table} custom ON custom.occurrence_id = original.occurrence_id
                         WHERE original.{$column} = ? AND custom.{$column} = ? LIMIT 1"
                    );
                    $overlap->execute([$id, $customId]);
                    if ($overlap->fetchColumn() !== false) {
                        throw new RuntimeException(
                            'Ein Termin enthält bereits beide Ressourcen. Entferne zuerst eine der beiden Zuordnungen.'
                        );
                    }
                    $this->pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE {$column} = ?")
                        ->execute([$id, $customId]);
                }
                $this->pdo->prepare('DELETE FROM resources WHERE id = ?')->execute([$customId]);
            }

            if ($resource['type'] === 'cabin' && $standardCabin !== null) {
                $update = $this->pdo->prepare(
                    'UPDATE resources SET name = :name, is_standard_cabin = :is_standard_cabin WHERE id = :id'
                );
                $update->execute(['name' => $name, 'is_standard_cabin' => $standardCabin ? 1 : 0, 'id' => $id]);
            } else {
                $update = $this->pdo->prepare('UPDATE resources SET name = :name WHERE id = :id');
                $update->execute(['name' => $name, 'id' => $id]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function reorder(string $type, array $orderedIds): void
    {
        $categoryId = $this->categoryId($type);
        $orderedIds = array_map(static function ($id): int {
            $validatedId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validatedId === false) {
                throw new RuntimeException('Die Ressourcenreihenfolge ist ungültig.');
            }

            return $validatedId;
        }, $orderedIds);
        if ($orderedIds === [] || count($orderedIds) !== count(array_unique($orderedIds))) {
            throw new RuntimeException('Die Ressourcenreihenfolge ist ungültig.');
        }

        $this->pdo->beginTransaction();
        try {
            $current = $this->pdo->prepare(
                'SELECT id FROM resources WHERE category_id = :category_id AND is_booking_cabin = 0 AND is_booking_pitch = 0 ORDER BY id FOR UPDATE'
            );
            $current->execute(['category_id' => $categoryId]);
            $currentIds = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
            $expectedIds = $orderedIds;
            sort($currentIds);
            sort($expectedIds);
            if ($currentIds !== $expectedIds) {
                throw new RuntimeException('Die Ressourcenliste wurde geändert. Lade die Seite neu und versuche es erneut.');
            }

            $update = $this->pdo->prepare(
                'UPDATE resources SET sort_order = :sort_order WHERE id = :id AND category_id = :category_id'
            );
            foreach ($orderedIds as $sortOrder => $resourceId) {
                $update->execute([
                    'sort_order' => $sortOrder,
                    'id' => $resourceId,
                    'category_id' => $categoryId,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function categoryId(string $code): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM resource_categories WHERE code = :code');
        $statement->execute(['code' => $code]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('Ressourcenkategorie ungültig.');
        }

        return (int) $id;
    }

    public function setActive(int $id, bool $active): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE resources SET is_active = :is_active WHERE id = :id'
        );
        $statement->execute(['is_active' => $active ? 1 : 0, 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $this->pdo->prepare('SELECT id FROM resources WHERE id = :id');
            $exists->execute(['id' => $id]);
            if ($exists->fetchColumn() === false) {
                throw new RuntimeException('Die Ressource wurde nicht gefunden.');
            }
        }
    }

    public function delete(int $id): int
    {
        $this->pdo->beginTransaction();
        try {
            $resource = $this->pdo->prepare(
                'SELECT id FROM resources WHERE id = :id FOR UPDATE'
            );
            $resource->execute(['id' => $id]);
            if ($resource->fetchColumn() === false) {
                throw new RuntimeException('Die Ressource wurde nicht gefunden.');
            }

            $bookings = $this->pdo->prepare(
                'SELECT occurrence_id
                 FROM booking_resource_assignments
                 WHERE resource_id = :resource_id
                 UNION
                 SELECT bca.occurrence_id
                 FROM booking_cabin_assignments bca
                 WHERE bca.cabin_id = :cabin_id'
            );
            $bookings->execute(['resource_id' => $id, 'cabin_id' => $id]);
            $occurrenceIds = array_map('intval', $bookings->fetchAll(PDO::FETCH_COLUMN));

            if ($occurrenceIds !== []) {
                $placeholders = implode(',', array_fill(0, count($occurrenceIds), '?'));
                $groupQuery = $this->pdo->prepare(
                    "SELECT DISTINCT group_id FROM booking_occurrences WHERE id IN ({$placeholders})"
                );
                $groupQuery->execute($occurrenceIds);
                $groupIds = array_map('intval', $groupQuery->fetchAll(PDO::FETCH_COLUMN));

                $this->pdo->prepare(
                    "DELETE FROM booking_overrides
                     WHERE new_assignment_id IN (
                         SELECT id FROM booking_resource_assignments WHERE occurrence_id IN ({$placeholders})
                     ) OR conflicting_assignment_id IN (
                         SELECT id FROM booking_resource_assignments WHERE occurrence_id IN ({$placeholders})
                     )"
                )->execute(array_merge($occurrenceIds, $occurrenceIds));

                $this->pdo->prepare(
                    "DELETE FROM booking_occurrences WHERE id IN ({$placeholders})"
                )->execute($occurrenceIds);

                if ($groupIds !== []) {
                    $groupPlaceholders = implode(',', array_fill(0, count($groupIds), '?'));
                    $this->pdo->prepare(
                        "DELETE FROM booking_groups
                         WHERE id IN ({$groupPlaceholders})
                           AND NOT EXISTS (
                               SELECT 1 FROM booking_occurrences
                               WHERE booking_occurrences.group_id = booking_groups.id
                           )"
                    )->execute($groupIds);
                }
            }

            $this->pdo->prepare('DELETE FROM resources WHERE id = :id')->execute(['id' => $id]);
            $this->pdo->commit();

            return count($occurrenceIds);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
