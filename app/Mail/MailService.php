<?php

declare(strict_types=1);

namespace WebsiteManager\Mail;

use RuntimeException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use WebsiteManager\Config\Configuration;

/** Envoi SMTP via Symfony Mailer, avec repli PHP mail() explicite. */
final class MailService implements MailerInterface
{
    /** @var array<string, mixed> */
    private readonly array $mail;

    public function __construct(Configuration $config)
    {
        $this->mail = $config->mail();
    }

    public function send(string $to, string $subject, string $text, ?string $html = null): void
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Adresse de destination invalide.');
        }
        if ($this->mail['transport'] === 'smtp') {
            $this->sendSmtp($to, $subject, $text, $html);
            return;
        }
        $this->sendNative($to, $subject, $text, $html);
    }

    private function sendSmtp(string $to, string $subject, string $text, ?string $html): void
    {
        $smtp = $this->mail['smtp'];
        $encryption = (string) $smtp['encryption'];
        $transport = new EsmtpTransport(
            (string) $smtp['host'],
            (int) $smtp['port'],
            $encryption === 'ssl',
        );
        if ($encryption === 'tls') {
            $transport->setRequireTls(true);
        }
        if ($encryption === 'none') {
            $transport->setAutoTls(false);
            $transport->setRequireTls(false);
        }
        $username = $smtp['username'] ?? '';
        if (is_string($username) && $username !== '') {
            $transport->setUsername($username);
            $transport->setPassword((string) ($smtp['password'] ?? ''));
        }
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout((float) ($smtp['timeout'] ?? 10));
        }

        $from = $this->mail['from'];
        $email = (new Email())
            ->from(new Address((string) $from['address'], (string) $from['name']))
            ->to($to)
            ->subject($subject)
            ->text($text);
        if ($html !== null && $html !== '') {
            $email->html($html);
        }

        try {
            (new Mailer($transport))->send($email);
        } catch (\Throwable $error) {
            throw new RuntimeException('Envoi SMTP impossible.', 0, $error);
        }
    }

    private function sendNative(string $to, string $subject, string $text, ?string $html): void
    {
        $from = $this->mail['from'];
        $headers = [
            'From: ' . $this->formatAddress((string) $from['name'], (string) $from['address']),
            'MIME-Version: 1.0',
            'Content-Type: ' . ($html !== null && $html !== '' ? 'text/html' : 'text/plain') . '; charset=UTF-8',
            'X-Mailer: PHP Website Manager',
        ];
        $body = $html !== null && $html !== '' ? $html : $text;
        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
        if (!@mail($to, $encodedSubject, $body, implode("\r\n", $headers))) {
            throw new RuntimeException('Envoi mail() impossible.');
        }
    }

    private function formatAddress(string $name, string $address): string
    {
        $safeName = str_replace(["\r", "\n", '"'], '', $name);
        return $safeName === '' ? $address : '"' . $safeName . '" <' . $address . '>';
    }
}
