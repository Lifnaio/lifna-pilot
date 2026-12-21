<?php

namespace App\Services\Demo\Simulated;

use App\Services\Demo\DemoStore;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Email in a demonstration environment (decision A56): every message Pilot would send is kept in
 * the simulated outbox instead, where testers can read it, and nothing reaches a mail provider.
 */
class DemoOutboxTransport extends AbstractTransport
{
    public const KEY = 'outbox';

    public function __construct(private readonly DemoStore $store)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        $this->store->push(self::KEY, [
            'id' => bin2hex(random_bytes(6)),
            'to' => array_map(fn (Address $address) => $address->toString(), $email->getTo()),
            'subject' => (string) $email->getSubject(),
            'text' => $this->text($email),
            'sent_at' => now()->toIso8601String(),
        ]);
    }

    private function text(Email $email): string
    {
        $text = $email->getTextBody();

        if (is_string($text) && trim($text) !== '') {
            return mb_substr($text, 0, 20000);
        }

        $html = (string) $email->getHtmlBody();

        return mb_substr(trim(html_entity_decode(strip_tags(preg_replace('#<(style|script)\b[^>]*>.*?</\1>#si', '', $html)))), 0, 20000);
    }

    public function __toString(): string
    {
        return 'demo-outbox';
    }
}
