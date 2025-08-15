<?php

namespace Jerry4Rahul\FacebookGraphSdk;

use Exception;
use Throwable;

/**
 * Class FacebookException
 *
 * Enhanced exception class for Facebook Graph API errors with detailed error information.
 *
 * @package Jerry4Rahul\FacebookGraphSdk
 */
class FacebookException extends Exception
{
    /**
     * @var string|null The error type from Facebook API
     */
    protected ?string $errorType = null;

    /**
     * @var int|null The error subcode from Facebook API
     */
    protected ?int $errorSubcode = null;

    /**
     * @var string|null The user title for the error
     */
    protected ?string $userTitle = null;

    /**
     * @var string|null The user message for the error
     */
    protected ?string $userMessage = null;

    /**
     * @var array Additional error data from Facebook API
     */
    protected array $errorData = [];

    /**
     * @var int|null HTTP status code
     */
    protected ?int $httpStatusCode = null;

    /**
     * @var string|null The Facebook trace ID for debugging
     */
    protected ?string $facebookTraceId = null;

    // Common Facebook API error codes
    public const ERROR_UNKNOWN = 1;
    public const ERROR_API_SERVICE = 2;
    public const ERROR_API_METHOD = 3;
    public const ERROR_API_TOO_MANY_CALLS = 4;
    public const ERROR_API_USER_TOO_MANY_CALLS = 17;
    public const ERROR_INVALID_ACCESS_TOKEN = 190;
    public const ERROR_ACCESS_TOKEN_EXPIRED = 463;
    public const ERROR_PERMISSIONS_ERROR = 200;
    public const ERROR_RATE_LIMIT = 613;
    public const ERROR_TEMPORARILY_BLOCKED = 368;
    public const ERROR_APPLICATION_LIMIT_REACHED = 4;
    public const ERROR_INVALID_PARAMETER = 100;
    public const ERROR_MISSING_PARAMETER = 2500;
    public const ERROR_UNSUPPORTED_OPERATION = 3001;

    /**
     * FacebookException constructor.
     *
     * @param string $message The exception message
     * @param int $code The exception code
     * @param Throwable|null $previous The previous throwable
     * @param string|null $errorType The Facebook error type
     * @param int|null $errorSubcode The Facebook error subcode
     * @param array $errorData Additional error data
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        ?string $errorType = null,
        ?int $errorSubcode = null,
        array $errorData = []
    ) {
        parent::__construct($message, $code, $previous);
        
        $this->errorType = $errorType;
        $this->errorSubcode = $errorSubcode;
        $this->errorData = $errorData;
        
        $this->parseErrorData($errorData);
    }

    /**
     * Creates a FacebookException from Facebook API error response.
     *
     * @param array $errorData The error data from Facebook API
     * @param int|null $httpStatusCode The HTTP status code
     * @param Throwable|null $previous The previous throwable
     *
     * @return static
     */
    public static function fromApiError(array $errorData, ?int $httpStatusCode = null, ?Throwable $previous = null): self
    {
        $message = $errorData['message'] ?? 'Unknown Facebook API error';
        $code = $errorData['code'] ?? self::ERROR_UNKNOWN;
        $type = $errorData['type'] ?? null;
        $subcode = $errorData['error_subcode'] ?? null;
        
        $exception = new self($message, $code, $previous, $type, $subcode, $errorData);
        $exception->httpStatusCode = $httpStatusCode;
        
        return $exception;
    }

    /**
     * Creates a FacebookException for authentication errors.
     *
     * @param string $message The error message
     * @param Throwable|null $previous The previous throwable
     *
     * @return static
     */
    public static function authenticationError(string $message = 'Authentication failed', ?Throwable $previous = null): self
    {
        return new self($message, self::ERROR_INVALID_ACCESS_TOKEN, $previous, 'OAuthException');
    }

    /**
     * Creates a FacebookException for rate limiting errors.
     *
     * @param string $message The error message
     * @param Throwable|null $previous The previous throwable
     *
     * @return static
     */
    public static function rateLimitError(string $message = 'Rate limit exceeded', ?Throwable $previous = null): self
    {
        return new self($message, self::ERROR_RATE_LIMIT, $previous, 'OAuthException');
    }

    /**
     * Creates a FacebookException for validation errors.
     *
     * @param string $message The error message
     * @param Throwable|null $previous The previous throwable
     *
     * @return static
     */
    public static function validationError(string $message, ?Throwable $previous = null): self
    {
        return new self($message, self::ERROR_INVALID_PARAMETER, $previous, 'GraphMethodException');
    }

    /**
     * Parses additional error data from Facebook API response.
     *
     * @param array $errorData
     */
    protected function parseErrorData(array $errorData): void
    {
        $this->userTitle = $errorData['error_user_title'] ?? null;
        $this->userMessage = $errorData['error_user_msg'] ?? null;
        $this->facebookTraceId = $errorData['fbtrace_id'] ?? null;
    }

    /**
     * Gets the Facebook error type.
     *
     * @return string|null
     */
    public function getErrorType(): ?string
    {
        return $this->errorType;
    }

    /**
     * Gets the Facebook error subcode.
     *
     * @return int|null
     */
    public function getErrorSubcode(): ?int
    {
        return $this->errorSubcode;
    }

    /**
     * Gets the user-friendly error title.
     *
     * @return string|null
     */
    public function getUserTitle(): ?string
    {
        return $this->userTitle;
    }

    /**
     * Gets the user-friendly error message.
     *
     * @return string|null
     */
    public function getUserMessage(): ?string
    {
        return $this->userMessage;
    }

    /**
     * Gets the Facebook trace ID for debugging.
     *
     * @return string|null
     */
    public function getFacebookTraceId(): ?string
    {
        return $this->facebookTraceId;
    }

    /**
     * Gets the HTTP status code.
     *
     * @return int|null
     */
    public function getHttpStatusCode(): ?int
    {
        return $this->httpStatusCode;
    }

    /**
     * Gets all error data from Facebook API.
     *
     * @return array
     */
    public function getErrorData(): array
    {
        return $this->errorData;
    }

    /**
     * Checks if this is an authentication-related error.
     *
     * @return bool
     */
    public function isAuthenticationError(): bool
    {
        return in_array($this->getCode(), [
            self::ERROR_INVALID_ACCESS_TOKEN,
            self::ERROR_ACCESS_TOKEN_EXPIRED,
            self::ERROR_PERMISSIONS_ERROR
        ]);
    }

    /**
     * Checks if this is a rate limiting error.
     *
     * @return bool
     */
    public function isRateLimitError(): bool
    {
        return in_array($this->getCode(), [
            self::ERROR_API_TOO_MANY_CALLS,
            self::ERROR_API_USER_TOO_MANY_CALLS,
            self::ERROR_RATE_LIMIT,
            self::ERROR_APPLICATION_LIMIT_REACHED
        ]) || $this->httpStatusCode === 429;
    }

    /**
     * Checks if this is a temporary error that might be retryable.
     *
     * @return bool
     */
    public function isRetryable(): bool
    {
        return $this->isRateLimitError() || 
               $this->getCode() === self::ERROR_TEMPORARILY_BLOCKED ||
               ($this->httpStatusCode && $this->httpStatusCode >= 500);
    }

    /**
     * Gets a detailed error summary for logging.
     *
     * @return array
     */
    public function getErrorSummary(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->getCode(),
            'type' => $this->errorType,
            'subcode' => $this->errorSubcode,
            'http_status' => $this->httpStatusCode,
            'trace_id' => $this->facebookTraceId,
            'user_title' => $this->userTitle,
            'user_message' => $this->userMessage,
            'is_authentication_error' => $this->isAuthenticationError(),
            'is_rate_limit_error' => $this->isRateLimitError(),
            'is_retryable' => $this->isRetryable()
        ];
    }

    /**
     * Returns a string representation of the exception with detailed information.
     *
     * @return string
     */
    public function __toString(): string
    {
        $str = parent::__toString();
        
        if ($this->errorType) {
            $str .= "\nFacebook Error Type: {$this->errorType}";
        }
        
        if ($this->errorSubcode) {
            $str .= "\nFacebook Error Subcode: {$this->errorSubcode}";
        }
        
        if ($this->facebookTraceId) {
            $str .= "\nFacebook Trace ID: {$this->facebookTraceId}";
        }
        
        if ($this->httpStatusCode) {
            $str .= "\nHTTP Status Code: {$this->httpStatusCode}";
        }
        
        return $str;
    }
}