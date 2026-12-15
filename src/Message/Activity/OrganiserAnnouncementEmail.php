<?php

declare(strict_types=1);

namespace App\Message\Activity;

/**
 * A message an organiser broadcasts to everyone signed up for an activity, not the confirmation a member receives
 * for their own sign-up. Recipients are snapshotted to {email, name, replacements} at dispatch time, so later
 * changes or removals do not alter the queued message; replacements are snapshotted for the same reason. See
 * {@see \App\Util\Activity\AnnouncementPlaceholders}.
 *
 * Dispatched as a single atomic enqueue and handled by
 * {@see \App\MessageHandler\Activity\OrganiserAnnouncementEmailHandler}, which sends one personalised email per
 * recipient and skips a recipient whose send fails. Routed to the bulk transport.
 *
 * The email has no locale: its boilerplate is always English; only the organiser's own subject/body text is in
 * whatever language they wrote.
 */
class OrganiserAnnouncementEmail
{
    /**
     * @param list<array{email: string, name: string, replacements: array<string, string>}> $recipients
     */
    public function __construct(
        private readonly string $subject,
        private readonly string $body,
        private readonly string $activityName,
        private readonly string $replyTo,
        private readonly array $recipients,
    ) {
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getActivityName(): string
    {
        return $this->activityName;
    }

    public function getReplyTo(): string
    {
        return $this->replyTo;
    }

    /**
     * @return list<array{email: string, name: string, replacements: array<string, string>}>
     */
    public function getRecipients(): array
    {
        return $this->recipients;
    }
}
