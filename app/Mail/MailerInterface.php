<?php

declare(strict_types=1);

namespace WebsiteManager\Mail;

interface MailerInterface
{
    public function send(string $to, string $subject, string $text, ?string $html = null): void;
}
