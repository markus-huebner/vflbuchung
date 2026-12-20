<?php
declare(strict_types=1);

namespace App;

interface MailSender
{
    public function send(string $recipient, string $subject, string $html, string $text): void;
}
