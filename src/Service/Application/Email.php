<?php

declare(strict_types=1);

namespace App\Service\Application;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Sending one of the application's e-mails.
 *
 * Every template extends `email/_base.html.twig` and fills its blocks, so the branding is in one file and a message
 * cannot go out without it. The template is named here and rendered by the mailer, rather than rendered to a string
 * first and passed to a wrapper: a pre-rendered string lets a caller send a body without the branding.
 *
 * A message has no reply-to unless the caller provides one. The register's mail about a member or a prospective
 * member does, {@see self::secretary()} being the secretary who is responsible for it; everything else is written
 * by the association, and the message itself states where a reply belongs.
 */
class Email
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly string $mailReplyToSecretaryAddress,
        private readonly string $mailReplyToSecretaryName,
    ) {
    }

    /**
     * @param array<string, mixed>  $context
     * @param Address[]             $alsoTo  further recipients of the same message, addressed openly
     * @param array<string, string> $headers
     */
    public function send(
        Address $recipient,
        string $subject,
        string $template,
        array $context = [],
        ?Address $replyTo = null,
        bool $bccReplyTo = false,
        array $alsoTo = [],
        array $headers = [],
    ): void {
        $message = new TemplatedEmail()
            ->to(
                $recipient,
                ...$alsoTo,
            )
            ->subject($subject)
            ->htmlTemplate($template);

        foreach ($headers as $name => $value) {
            $message->getHeaders()->addTextHeader(
                $name,
                $value,
            );
        }

        if (null === $replyTo) {
            $this->mailer->send($message->context($context));

            return;
        }

        // The footer of the register's base template shows this address as the way to reach a person.
        $message->replyTo($replyTo)
            ->context($context + ['secretary_email' => $replyTo->getAddress()]);

        if ($bccReplyTo) {
            $message->bcc($replyTo);
        }

        $this->mailer->send($message);
    }

    /**
     * The secretary, who is responsible for what the register sends about a member, and the only reply-to the
     * application has: every other message is written by the association and states where a reply belongs.
     */
    public function secretary(): Address
    {
        return new Address(
            $this->mailReplyToSecretaryAddress,
            $this->mailReplyToSecretaryName,
        );
    }
}
