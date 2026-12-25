<?php
declare(strict_types=1);

namespace App;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class Mailer implements MailSender
{
    public static function header(string $heading, string $icon): string
    {
        return '<!doctype html><html lang="de"><body style="margin:0;padding:32px 12px;background:#eef0ec;'
            . 'font-family:Arial,Helvetica,sans-serif;color:#16120f">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center">'
            . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;'
            . 'width:100%;background:#fff;border-radius:16px;overflow:hidden">'
            . '<tr><td style="padding:28px 32px;background:#141210;border-bottom:3px solid #e1141b;color:#fff">'
            . '<img src="cid:vfl-fussball-logo" alt="VfL Kaufering Fußball 1948" width="285" height="44" '
            . 'style="display:block;width:285px;max-width:100%;height:auto;margin:0 0 20px">'
            . '<div style="font-size:13px;letter-spacing:1px;text-transform:uppercase">Platz- und Busbelegung</div>'
            . '<h1 style="font-size:24px;line-height:1.3;margin:10px 0 0">'
            . self::icon($icon) . Security::escape($heading) . '</h1></td></tr>';
    }

    public static function icon(string $type): string
    {
        [$symbol, $label] = match ($type) {
            'pitch' => ['&#9917;', 'Platzbelegung'],
            'vehicle' => ['&#128656;', 'Fahrzeugbuchung'],
            'cabin' => ['&#128682;', 'Kabinenbelegung'],
            'registration' => ['&#128203;', 'Registrierung'],
            'invitation' => ['&#128232;', 'Einladung'],
            'password' => ['&#128272;', 'Passwort'],
            'setup' => ['&#9881;', 'Einrichtung'],
            default => throw new RuntimeException('Das E-Mail-Symbol ist ungültig.'),
        };
        return '<span role="img" aria-label="' . $label . '" style="font-size:28px;line-height:1">'
            . $symbol . '</span> ';
    }

    public static function card(string $intro, array $fields = [], ?string $url = null, string $linkLabel = '', bool $highlightFirst = false, string $heading = ''): string
    {
        $html = '<div style="padding:16px;margin:0 0 14px;background:#f5f4f2;border:1px solid #dedbd8;border-radius:12px">'
            . ($heading === '' ? '' : '<h2 style="font-size:17px;margin:0 0 10px">' . Security::escape($heading) . '</h2>')
            . ($intro === '' ? '' : '<p style="margin:0 0 10px">' . nl2br(Security::escape($intro), false) . '</p>');
        if ($fields !== []) {
            $html .= '<table role="presentation" cellspacing="0" cellpadding="0" style="font-size:14px;line-height:1.4">';
            foreach ($fields as $index => [$label, $value]) {
                $html .= '<tr><td style="padding:2px 14px 2px 0;color:#6f6863;vertical-align:top">'
                    . Security::escape($label) . '</td><td style="padding:2px 0'
                    . ($highlightFirst && $index === 0 ? ';font-size:16px;font-weight:bold' : '') . '">'
                    . nl2br(Security::escape($value), false) . '</td></tr>';
            }
            $html .= '</table>';
        }
        if ($url !== null && $url !== '') {
            $html .= '<p style="margin:14px 0 0"><a href="' . Security::escape($url)
                . '" style="color:#e1141b;font-weight:bold">' . Security::escape($linkLabel) . '</a></p>';
        }
        return $html . '</div>';
    }

    public static function footer(string $description = 'Automatische Benachrichtigung'): string
    {
        return '<tr><td style="padding:18px 32px;background:#f5f4f2;color:#6f6863;font-size:12px">'
            . Security::escape($description) . ' von Platz- und Busbelegung - VfL Kaufering'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    public function __construct(private readonly Config $config)
    {
    }

    public function send(string $recipient, string $subject, string $html, string $text): void
    {
        $from = $this->config->get('MAIL_FROM');
        if ($from === '') {
            throw new RuntimeException('Der E-Mail-Versand ist nicht konfiguriert.');
        }
        $transport = $this->config->has('MAIL_TRANSPORT') && $this->config->get('MAIL_TRANSPORT') !== ''
            ? $this->config->get('MAIL_TRANSPORT')
            : 'mail';
        if ($transport === 'mail' && !function_exists('mail')) {
            error_log('Mailversand fehlgeschlagen: PHP mail() ist nicht verfügbar.');
            throw new RuntimeException('Die PHP-Funktion mail() ist auf dem Webserver nicht verfügbar. Bitte kontaktiere den Hoster.');
        }
        if (!in_array($transport, ['mail', 'smtp', 'smtp-auth'], true)) {
            throw new RuntimeException('Die konfigurierte Versandart ist ungültig.');
        }

        $mail = new PHPMailer(true);
        try {
            $usesSmtp = in_array($transport, ['smtp', 'smtp-auth'], true);
            if ($usesSmtp) {
                $mail->isSMTP();
                $mail->Timeout = 20;
                $mail->Host = $this->config->get('MAIL_HOST');
                $mail->Port = (int) $this->config->get('MAIL_PORT');
                $mail->SMTPSecure = match ($this->config->get('MAIL_ENCRYPTION')) {
                    'tls' => PHPMailer::ENCRYPTION_STARTTLS,
                    'ssl' => PHPMailer::ENCRYPTION_SMTPS,
                    'none' => '',
                    default => throw new RuntimeException('Die SMTP-Verschlüsselung ist ungültig.'),
                };
                $mail->SMTPAuth = $transport === 'smtp-auth'
                    || ($transport === 'smtp' && $this->config->has('MAIL_USERNAME')
                        && $this->config->get('MAIL_USERNAME') !== '');
                if ($mail->SMTPAuth) {
                    $mail->Username = $this->config->get('MAIL_USERNAME');
                    $mail->Password = $this->config->get('MAIL_PASSWORD');
                }
            } else {
                $mail->isMail();
            }
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($from, $this->config->get('MAIL_FROM_NAME'));
            if ($this->config->has('MAIL_REPLY_TO') && $this->config->get('MAIL_REPLY_TO') !== '') {
                $mail->addReplyTo($this->config->get('MAIL_REPLY_TO'));
            }
            $mail->addAddress($recipient);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $html;
            $mail->AltBody = $text;
            if (str_contains($html, 'cid:vfl-fussball-logo')) {
                $mail->addEmbeddedImage(
                    dirname(__DIR__) . '/assets/images/vfl-fussball-logo-email.png',
                    'vfl-fussball-logo',
                    'vfl-fussball-logo.png',
                    'base64',
                    'image/png'
                );
            }
            $mail->send();
        } catch (Exception $exception) {
            error_log('Mailversand fehlgeschlagen: ' . $exception->getMessage());
            $authenticationFailed = in_array($transport, ['smtp', 'smtp-auth'], true)
                && str_contains(strtolower($exception->getMessage()), 'authenticat');
            $failureMessage = $authenticationFailed
                ? 'Die SMTP-Anmeldung wurde abgelehnt. Prüfe SMTP-Benutzername und Passwort.'
                : (in_array($transport, ['smtp', 'smtp-auth'], true)
                    ? 'Die E-Mail konnte nicht über den SMTP-Server versendet werden. Prüfe SMTP-Host, Port und Verschlüsselung.'
                    : 'Die E-Mail konnte nicht über PHP mail() an den Maildienst übergeben werden. Prüfe die Absenderadresse und die Mail-Konfiguration des Webservers.');
            throw new RuntimeException(
                $failureMessage,
                0,
                $exception
            );
        }
    }
}
