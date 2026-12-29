<?php

declare(strict_types=1);

namespace App\Kernel\Errors;

use RuntimeException;

/** Every expected refusal in the platform. The code is the contract; the message is English fallback text. */
final class DomainError extends RuntimeException
{
    /** code => [http status, retryable, message] */
    public const CATALOG = [
        'INVALID_STATE_TRANSITION' => [409, false, 'This item has already moved on. Refresh to see its current state.'],
        'STALE_ASSIGNMENT_VERSION' => [409, false, 'This withdrawal is no longer assigned to you.'],
        'REASON_CONFIGURATION_CHANGED' => [409, false, 'This reason was changed. Please choose again.'],
        'STALE_RESOURCE_VERSION' => [409, false, 'Someone else changed this first. Refresh and try again.'],
        'PROCESSING_IN_PROGRESS' => [409, true, 'This request is already being processed.'],
        'EXTERNAL_REFERENCE_ALREADY_USED' => [409, false, 'This transaction reference was already used.'],
        'DUAL_APPROVAL_INVALID' => [409, false, 'This approval is no longer valid.'],
        'UNPAID_CONFIRMATION_REQUIRED' => [422, false, 'Have you already sent money for this withdrawal? If yes, do not cancel or redirect. Enter the payout transaction reference instead.'],
        'INSUFFICIENT_AVAILABLE_FLOAT' => [422, false, 'There is not enough available balance for this.'],
        'IDEMPOTENCY_PAYLOAD_MISMATCH' => [422, false, 'This idempotency key was already used with different data.'],
        'LIMIT_EXCEEDED' => [422, false, 'This is outside the allowed limit.'],
        'CAP_EXCEEDED' => [422, false, 'The daily limit has been reached.'],
        'RELATED_DEPOSIT_INELIGIBLE' => [422, false, 'That earlier deposit cannot be linked.'],
        'VALIDATION_FAILED' => [422, false, 'Some of the information is missing or not valid.'],
        'PLAYER_NOT_FOUND' => [422, false, 'No player was found with this ID.'],
        'LIMITS_NOT_CONFIRMED' => [409, false, 'You must set your limits before you can start.'],
        'IDEMPOTENCY_KEY_REQUIRED' => [400, false, 'The Idempotency-Key header is required.'],
        'BAD_REQUEST' => [400, false, 'The request could not be read.'],
        'DUAL_APPROVAL_REQUIRED' => [403, false, 'A second person must approve this.'],
        'FORBIDDEN' => [403, false, 'You do not have permission to do this.'],
        'MFA_REAUTH_REQUIRED' => [403, true, 'Enter your 6-digit code to continue.'],
        'MFA_ENROLMENT_REQUIRED' => [403, false, 'Set up two-factor sign-in first.'],
        'TENANT_MISMATCH' => [403, false, 'This is not available.'],
        'FEATURE_DISABLED' => [403, false, 'This feature is switched off.'],
        'UNAUTHENTICATED' => [401, false, 'Please sign in.'],
        'SESSION_INVALID' => [401, false, 'This session has ended.'],
        'SIGNATURE_INVALID' => [401, false, 'The signature could not be verified.'],
        'RESOURCE_NOT_FOUND' => [404, false, 'Not found.'],
        'TENANT_NOT_FOUND' => [404, false, 'Not found.'],
        'UNSUPPORTED_MEDIA_TYPE' => [415, false, 'Send the request as JSON.'],
        'RATE_LIMITED' => [429, true, 'Too many requests. Please wait a moment.'],
        'PROVIDER_UNAVAILABLE' => [503, true, 'This service is not available at the moment.'],
        'SERVICE_UNAVAILABLE' => [503, true, 'This is temporarily unavailable.'],
        'MISSING_TENANT_CONTEXT' => [500, false, 'Something went wrong.'],
        'INTERNAL_ERROR' => [500, false, 'Something went wrong.'],
    ];

    /**
     * @param  array<string, string>|null  $fields
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly ?string $detail = null,
        public readonly ?array $fields = null,
        public readonly array $extra = [],
    ) {
        parent::__construct($errorCode.($detail === null ? '' : ': '.$detail));
    }

    /** @param array<string, string> $fields */
    public static function validation(array $fields, ?string $detail = null): self
    {
        return new self('VALIDATION_FAILED', $detail, $fields);
    }

    public static function notFound(): self
    {
        return new self('RESOURCE_NOT_FOUND');
    }

    /** @param array<string, mixed> $extra */
    public static function because(string $code, ?string $detail = null, array $extra = []): self
    {
        return new self($code, $detail, null, $extra);
    }

    public function status(): int
    {
        return self::CATALOG[$this->errorCode][0] ?? 500;
    }

    public function retryable(): bool
    {
        return self::CATALOG[$this->errorCode][1] ?? false;
    }

    /** @return array<string, mixed> */
    public function envelope(string $correlationId): array
    {
        $body = [
            'code' => $this->errorCode,
            'message' => self::CATALOG[$this->errorCode][2] ?? 'Something went wrong.',
            'detail' => $this->detail,
            'correlation_id' => $correlationId,
            'retryable' => $this->retryable(),
        ];
        if ($this->fields !== null) {
            $body['fields'] = $this->fields;
        }

        return $body + $this->extra;
    }
}
