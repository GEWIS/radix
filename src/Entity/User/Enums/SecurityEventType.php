<?php

declare(strict_types=1);

namespace App\Entity\User\Enums;

use Psr\Log\LogLevel;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Everything the application records about who got into an account and what they were allowed to do once there.
 *
 * One case per thing that happened, rather than a free-text message, because these are read back: the administration
 * filters on them, a data export names them, and answering "why was this member signed out" means matching a report
 * against a case rather than grepping for a sentence a developer has since reworded.
 *
 * Adding a case is cheap and expected. Renaming the *value* of one is not: the values are written to the database and
 * to half a year of log files, and a renamed value silently splits one event into two.
 */
enum SecurityEventType: string
{
    // Getting in, and failing to.
    case SignInSucceeded = 'sign_in_succeeded';
    case SignInFailed = 'sign_in_failed';
    case SignInRefused = 'sign_in_refused';
    case SignedOut = 'signed_out';
    case ReloginForced = 'relogin_forced';

    // Re-proving an open session before it may do something serious.
    case SudoGranted = 'sudo_granted';
    case SudoRefused = 'sudo_refused';

    // Acting as another user.
    case ImpersonationStarted = 'impersonation_started';
    case ImpersonationStopped = 'impersonation_stopped';

    // Machine callers.
    case ApiTokenRejected = 'api_token_rejected';
    case ApiRateLimitExceeded = 'api_rate_limit_exceeded';

    // What was done with the account itself.
    case DataExportRequested = 'data_export_requested';
    case DataExportDownloaded = 'data_export_downloaded';

    public function category(): SecurityEventCategory
    {
        return match ($this) {
            self::SignInSucceeded,
            self::SignInFailed,
            self::SignInRefused,
            self::SignedOut,
            self::ReloginForced => SecurityEventCategory::Authentication,
            self::SudoGranted,
            self::SudoRefused => SecurityEventCategory::Elevation,
            self::ImpersonationStarted,
            self::ImpersonationStopped => SecurityEventCategory::Delegation,
            self::ApiTokenRejected,
            self::ApiRateLimitExceeded => SecurityEventCategory::Api,
            self::DataExportRequested,
            self::DataExportDownloaded => SecurityEventCategory::Account,
        };
    }

    /**
     * How loudly the event is written to the log. The `security` channel keeps everything from `info` up
     * unconditionally, so this decides what an alert on the file would be built to watch rather than whether the
     * record survives at all.
     */
    public function level(): string
    {
        return match ($this) {
            self::SignInSucceeded,
            self::SignedOut,
            self::SudoGranted,
            self::DataExportRequested,
            self::DataExportDownloaded => LogLevel::INFO,
            self::SignInFailed,
            self::SignInRefused,
            self::ReloginForced,
            self::SudoRefused,
            self::ImpersonationStarted,
            self::ImpersonationStopped => LogLevel::NOTICE,
            self::ApiTokenRejected,
            self::ApiRateLimitExceeded => LogLevel::CRITICAL,
        };
    }

    public function isRecorded(): bool
    {
        return true;
    }

    /**
     * What the administration's security log shows in the event column. A sentence in the passive: the subject of the
     * row is named in a column of its own, and half of these have no actor to put in front of the verb.
     */
    public function label(): TranslatableMessage
    {
        return match ($this) {
            self::SignInSucceeded => new TranslatableMessage('Signed in'),
            self::SignInFailed => new TranslatableMessage('Sign-in failed'),
            self::SignInRefused => new TranslatableMessage('Sign-in refused for this account'),
            self::SignedOut => new TranslatableMessage('Signed out'),
            self::ReloginForced => new TranslatableMessage('Sign-in required again'),
            self::SudoGranted => new TranslatableMessage('Identity confirmed'),
            self::SudoRefused => new TranslatableMessage('Identity confirmation failed'),
            self::ImpersonationStarted => new TranslatableMessage('Impersonation started'),
            self::ImpersonationStopped => new TranslatableMessage('Impersonation stopped'),
            self::ApiTokenRejected => new TranslatableMessage('API token refused'),
            self::ApiRateLimitExceeded => new TranslatableMessage('API rate limit exceeded'),
            self::DataExportRequested => new TranslatableMessage('Data export requested'),
            self::DataExportDownloaded => new TranslatableMessage('Data export downloaded'),
        };
    }
}
