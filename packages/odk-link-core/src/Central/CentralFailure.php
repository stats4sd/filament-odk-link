<?php

namespace Stats4sd\OdkLink\Core\Central;

/**
 * Why a request to ODK Central failed. The value is the operation failure code; its sentence is
 * `odk-link::operations.failures.{value}`.
 */
enum CentralFailure: string
{
    case NotConfigured = 'central_not_configured';
    case Unreachable = 'central_unreachable';
    case Unavailable = 'central_unavailable';
    case AuthenticationFailed = 'central_authentication_failed';
    case Forbidden = 'central_forbidden';
    case NotFound = 'central_not_found';
    case Conflict = 'central_conflict';
    case Rejected = 'central_rejected';
    case UnexpectedResponse = 'central_unexpected_response';

    /** The failure an answer with this status is. A 2xx is never passed here. */
    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 401 => self::AuthenticationFailed,
            $status === 403 => self::Forbidden,
            $status === 404 => self::NotFound,
            $status === 409 => self::Conflict,
            $status === 408, $status === 429, $status >= 500 => self::Unavailable,
            $status >= 400 => self::Rejected,
            default => self::UnexpectedResponse,
        };
    }

    /** True when the cause is the server or the platform's account, not the subject the request was for. */
    public function isGlobal(): bool
    {
        return match ($this) {
            self::NotFound, self::Conflict, self::Rejected => false,
            default => true,
        };
    }
}
