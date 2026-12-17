<?php

namespace d3yii2\d3pop3\components;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Wraps a mailer transport and remembers the exception of the last send.
 *
 * yii\symfonymailer\Mailer catches send exceptions and only returns false, so D3Mail could not tell why a mail
 * was not sent. The exception is passed on unchanged: the mailer still handles it as before.
 */
class RecordingTransport implements TransportInterface
{
    /** SMTP replies meaning the recipient address does not exist or is not accepted (permanent) */
    public const RECIPIENT_REJECTED_CODES = [550, 551, 553];

    private TransportInterface $transport;
    private ?Throwable $lastException = null;

    public function __construct(TransportInterface $transport)
    {
        $this->transport = $transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->lastException = null;
        try {
            return $this->transport->send($message, $envelope);
        } catch (Throwable $e) {
            $this->lastException = $e;
            throw $e;
        }
    }

    public function getLastException(): ?Throwable
    {
        return $this->lastException;
    }

    /**
     * Only the RCPT TO step expects "250/251/252" (Symfony SmtpTransport message text): a 550 after MAIL FROM or
     * DATA is a sender, relay or content rejection, not a bad recipient
     */
    public function isRecipientRejected(): bool
    {
        return $this->lastException instanceof UnexpectedResponseException
            && in_array($this->lastException->getCode(), self::RECIPIENT_REJECTED_CODES, true)
            && str_contains($this->lastException->getMessage(), '"250/251/252"');
    }

    public function __toString(): string
    {
        return (string)$this->transport;
    }
}
