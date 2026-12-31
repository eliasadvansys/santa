<?php

declare(strict_types=1);

namespace Santa;

use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Plain-text mail over the hosting's SMTP. Built from separate host/port/user/password keys so a
 * password with special characters never needs URL-encoding. One SMTP connection per request (the
 * draw sends a letter to every member). Failures are logged, not shown: a missing letter must not
 * break the page.
 */
final class Mailer
{
    private ?SymfonyMailer $mailer = null;

    public function __construct(private Config $config)
    {
    }

    public function send(string $to, string $subject, string $body): bool
    {
        $mailer = $this->mailer();
        if ($mailer === null) {
            return false;
        }
        try {
            $mailer->send((new Email())
                ->from(new Address($this->config->mailFrom(), 'Secret Santa'))
                ->replyTo($this->config->contact())
                ->to($to)
                ->subject($subject)
                ->text($body));

            return true;
        } catch (\Throwable $e) {
            error_log('santa: mail failed: ' . $e->getMessage());

            return false;
        }
    }

    private function mailer(): ?SymfonyMailer
    {
        if ($this->mailer !== null) {
            return $this->mailer;
        }
        $smtp = $this->config->smtp();
        if ($smtp['host'] === '' || ($smtp['user'] !== '' && $smtp['password'] === '')) {
            error_log('santa: SMTP is not configured, mail not sent');

            return null;
        }
        // port 465: implicit TLS; other ports (587): STARTTLS when the server offers it
        $transport = new EsmtpTransport($smtp['host'], $smtp['port'], $smtp['port'] === 465 ? true : null);
        if ($smtp['user'] !== '') {
            if ($smtp['port'] !== 465) {
                $transport->setRequireTls(true); // never send the password before STARTTLS
            }
            $transport->setUsername($smtp['user']);
            $transport->setPassword($smtp['password']);
        }

        return $this->mailer = new SymfonyMailer($transport);
    }
}
