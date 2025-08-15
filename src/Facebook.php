<?php

declare(strict_types=1);

namespace Jerry4Rahul\FacebookGraphSdk;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Query;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use CURLFile;

/**
 * Facebook Graph API SDK
 *
 * A comprehensive PHP SDK for interacting with the Facebook Graph API.
 * Provides methods for authentication, posting content, retrieving data,
 * and managing Facebook resources with built-in error handling, validation,
 * pagination support, and rate limiting.
 *
 * @package Jerry4Rahul\FacebookGraphSdk
 * @author Jerry4Rahul
 * @version 2.0.0
 * @since 1.0.0
 */

class Facebook
{
    /**
     * @const string The default Graph API version.
     */
    const DEFAULT_GRAPH_VERSION = 'v18.0';

    /**
     * @const string The name of the environment variable that contains the app ID.
     */
    const APP_ID_ENV_NAME = 'FACEBOOK_APP_ID';

    /**
     * @const string The name of the environment variable that contains the app secret.
     */
    const APP_SECRET_ENV_NAME = 'FACEBOOK_APP_SECRET';

    /**
     * @const string The base URI for the Graph API.
     */
    const BASE_URI = 'https://graph.facebook.com';

    /**
     * @const int Default timeout for API requests in seconds.
     */
    const DEFAULT_TIMEOUT = 30;

    /**
     * @const int Maximum retry attempts for failed requests.
     */
    const MAX_RETRY_ATTEMPTS = 3;

    /**
     * @const array Rate limit headers to check.
     */
    const RATE_LIMIT_HEADERS = [
        'x-app-usage',
        'x-page-usage',
        'x-ad-account-usage'
    ];

    /**
     * The FacebookApp entity containing app credentials.
     */
    protected FacebookApp $app;

    /**
     * The OAuth 2.0 client service for authentication.
     */
    protected ?OAuth2Client $oAuth2Client = null;

    /**
     * The default access token for API requests.
     */
    protected ?string $defaultAccessToken = null;

    /**
     * The Graph API version to use for requests.
     */
    protected string $graphVersion;

    /**
     * Logger instance for debugging and monitoring API requests.
     */
    protected LoggerInterface $logger;

    /**
     * Request timeout in seconds for HTTP requests.
     */
    protected int $timeout;

    /**
     * Maximum retry attempts for failed requests.
     */
    protected int $maxRetryAttempts;

    /**
     * Rate limit usage tracking for API monitoring.
     * 
     * @var array<string, mixed>
     */
    protected array $rateLimitUsage = [];

    /**
     * Instantiates a new Facebook super-class object.
     *
     * @param array $config Configuration options
     *
     * @throws FacebookException
     */
    public function __construct(array $config = [])
    {
        $appId = $config['app_id'] ?? $_ENV[static::APP_ID_ENV_NAME] ?? null;
        $appSecret = $config['app_secret'] ?? $_ENV[static::APP_SECRET_ENV_NAME] ?? null;

        if (!$appId || !$appSecret) {
            throw new FacebookException('Required "app_id" or "app_secret" not supplied in config and could not find fallback environment variable "' . static::APP_ID_ENV_NAME . '" or "' . static::APP_SECRET_ENV_NAME . '"');
        }

        // Validate app credentials
        $this->validateAppCredentials($appId, $appSecret);

        $this->app = new FacebookApp($appId, $appSecret);
        $this->graphVersion = $config['default_graph_version'] ?? static::DEFAULT_GRAPH_VERSION;
        $this->logger = $config['logger'] ?? new NullLogger();
        $this->timeout = $config['timeout'] ?? static::DEFAULT_TIMEOUT;
        $this->maxRetryAttempts = $config['max_retry_attempts'] ?? static::MAX_RETRY_ATTEMPTS;

        // Validate configuration
        $this->validateConfiguration();

        if (isset($config['default_access_token'])) {
            $this->setDefaultAccessToken($config['default_access_token']);
        }
    }

    /**
     * Validates app credentials.
     *
     * @param string $appId
     * @param string $appSecret
     *
     * @throws FacebookException
     */
    protected function validateAppCredentials(string $appId, string $appSecret): void
    {
        if (empty(trim($appId))) {
            throw FacebookException::validationError('App ID cannot be empty');
        }

        if (empty(trim($appSecret))) {
            throw FacebookException::validationError('App secret cannot be empty');
        }

        if (!is_numeric($appId)) {
            throw FacebookException::validationError('App ID must be numeric');
        }

        if (strlen($appSecret) < 32) {
            throw FacebookException::validationError('App secret appears to be invalid (too short)');
        }
    }

    /**
     * Validates configuration settings.
     *
     * @throws FacebookException
     */
    protected function validateConfiguration(): void
    {
        if ($this->timeout <= 0) {
            throw FacebookException::validationError('Timeout must be greater than 0');
        }

        if ($this->maxRetryAttempts < 0) {
            throw FacebookException::validationError('Max retry attempts cannot be negative');
        }

        if (!preg_match('/^v\d+\.\d+$/', $this->graphVersion)) {
            throw FacebookException::validationError('Invalid Graph API version format');
        }
    }

    /**
     * Returns the Facebook App entity.
     *
     * @return FacebookApp
     */
    public function getApp(): FacebookApp
    {
        return $this->app;
    }

    /**
     * Returns the OAuth 2.0 client service.
     *
     * @return OAuth2Client
     */
    public function getOAuth2Client(): OAuth2Client
    {
        if ($this->oAuth2Client === null) {
            $app = $this->getApp();
            $this->oAuth2Client = new OAuth2Client($app);
        }

        return $this->oAuth2Client;
    }

    /**
     * Returns the logger instance.
     *
     * @return LoggerInterface
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Sets the logger instance.
     *
     * @param LoggerInterface $logger
     *
     * @return $this
     */
    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * Returns the current rate limit usage tracking data.
     *
     * @return array<string, mixed> Rate limit usage information
     */
    public function getRateLimitUsage(): array
    {
        return $this->rateLimitUsage;
    }

    /**
     * Returns the default access token for API requests.
     *
     * @return string The default access token
     * @throws FacebookException When no default access token is set
     */
    public function getDefaultAccessToken(): string
    {
        if ($this->defaultAccessToken === null) {
            throw FacebookException::authenticationError('No default access token set');
        }
        return $this->defaultAccessToken;
    }

    /**
     * Sets the default access token to use with requests.
     *
     * @param string $accessToken The access token to use by default
     *
     * @return $this For method chaining
     *
     * @throws FacebookException When the access token is invalid
     */
    public function setDefaultAccessToken(string $accessToken): self
    {
        $this->validateAccessToken($accessToken);
        $this->defaultAccessToken = $accessToken;
        return $this;
    }

    /**
     * Validates an access token format and basic requirements.
     *
     * @param string $accessToken The access token to validate
     *
     * @throws FacebookException When the access token is invalid or malformed
     */
    protected function validateAccessToken(string $accessToken): void
    {
        if (empty(trim($accessToken))) {
            throw FacebookException::validationError('Access token cannot be empty');
        }

        // Basic validation for Facebook access token format
        if (strlen($accessToken) < 10) {
            throw FacebookException::validationError('Access token appears to be invalid (too short)');
        }
    }

    /**
     * Validates if an access token is still valid by making a test API call.
     *
     * @param string|null $accessToken The access token to validate (uses default if null)
     *
     * @return bool True if the token is valid, false otherwise
     */
    public function validateTokenExpiry(?string $accessToken = null): bool
    {
        $token = $accessToken ?: $this->defaultAccessToken;

        if (!$token) {
            return false;
        }

        try {
            $response = $this->get('me', ['fields' => 'id'], $token);
            return isset($response['id']);
        } catch (FacebookException $e) {
            $this->logger->warning('Token validation failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Exchanges a short-lived access token with a long-lived access token.
     *
     * @param string $accessToken The short-lived access token to exchange
     *
     * @return array<string, mixed> Response containing the long-lived access token and expiry info
     *
     * @throws FacebookException When the token exchange fails
     */
    public function getLongLivedAccessToken(string $accessToken): array
    {
        $params = [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->app->getId(),
            'client_secret' => $this->app->getSecret(),
            'fb_exchange_token' => $accessToken,
        ];

        $response = $this->get('oauth/access_token', $params, $accessToken);
        if (!isset($response['access_token'])) {
            throw new FacebookException('Access token was not returned from Graph.', 401);
        }

        return $response;
    }

    /**
     * Returns the permissions for the given access token.
     *
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> List of permissions
     *
     * @throws FacebookException When the API request fails
     */
    public function getPermissions(?string $accessToken = null): array
    {
        $params = [
            'fields' => 'permissions',
        ];

        $response = $this->get('me', $params, $accessToken);
        if (!isset($response['permissions'])) {
            throw new FacebookException('Permissions were not returned from Graph.', 401);
        }

        return $response['permissions'];
    }

    /**
     * Returns the Facebook user data for the given access token.
     *
     * @param array<string>|string $fields Specific fields to retrieve
     * @param array $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> User data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    public function me(array|string $fields = [], array $params = [], ?string $accessToken = null): array
    {
        $params = $this->addFieldsToParams($params, $fields);
        $endpoint = 'me';
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Validates a user ID format and requirements.
     *
     * @param string $userId The user ID to validate
     *
     * @throws FacebookException When the user ID is invalid or malformed
     */
    protected function validateUserId(string $userId): void
    {
        if (empty(trim($userId))) {
            throw FacebookException::validationError('User ID cannot be empty');
        }

        if ($userId !== 'me' && !is_numeric($userId) && !preg_match('/^[a-zA-Z0-9._-]+$/', $userId)) {
            throw FacebookException::validationError('Invalid user ID format');
        }
    }

    /**
     * Returns the Facebook pages for the given user.
     *
     * @param array<string>|string $fields Specific fields to retrieve
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array<string, mixed> List of pages data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or user ID is invalid
     */
    public function pages(array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = 'me/accounts';
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Returns the posts for the given Facebook page or user.
     *
     * @param string $id The Facebook page or user ID
     * @param array<string>|string $fields Specific fields to retrieve
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array<string, mixed> List of posts data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or ID is invalid
     */
    public function posts(string $id, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validatePageId($id);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$id}/posts";
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Validates a page ID format and requirements.
     *
     * @param string $pageId The page ID to validate
     *
     * @throws FacebookException When the page ID is invalid or malformed
     */
    protected function validatePageId(string $pageId): void
    {
        if (empty(trim($pageId))) {
            throw FacebookException::validationError('Page ID cannot be empty');
        }

        if (!is_numeric($pageId) && !preg_match('/^[a-zA-Z0-9._-]+$/', $pageId)) {
            throw FacebookException::validationError('Invalid page ID format');
        }
    }

    /**
     * Creates a post on the given Facebook page.
     *
     * @param string $pageId The Facebook page ID
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or parameters are invalid
     */
    public function createPost(string $pageId, array $params, ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $this->validatePostParams($params);
        $endpoint = "{$pageId}/feed";
        return $this->post($endpoint, $params, $accessToken);
    }

    /**
     * Updates an existing post.
     *
     * @param string $postId The post ID
     * @param array<string, mixed> $params The parameters to send with the request
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or post ID is invalid
     */
    public function updatePost(string $postId, array $params = []): array
    {
        $this->validatePostId($postId);
        return $this->post($postId, $params);
    }

    /**
     * Deletes a post.
     *
     * @param string $postId The post ID
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function deletePost(string $postId): array
    {
        $this->validatePostId($postId);
        return $this->delete($postId);
    }

    /**
     * Validates post parameters.
     *
     * @param array $params
     *
     * @throws FacebookException
     */
    protected function validatePostParams(array $params): void
    {
        if (empty($params['message']) && empty($params['link']) && empty($params['source']) && empty($params['attached_media'])) {
            throw FacebookException::validationError('Post must contain at least a message, link, or media source');
        }

        if (
            !empty($params['link']) &&
            (!filter_var($params['link'], FILTER_VALIDATE_URL) ||
                !str_starts_with(strtolower($params['link']), 'http'))
        ) {
            throw FacebookException::validationError('Link must be a valid HTTP/HTTPS URL');
        }
    }

    /**
     * Validates a post ID format and requirements.
     *
     * @param string $postId The post ID to validate
     *
     * @throws FacebookException When the post ID is invalid or malformed
     */
    protected function validatePostId(string $postId): void
    {
        if (empty(trim($postId))) {
            throw FacebookException::validationError('Post ID cannot be empty');
        }

        if (!preg_match('/^\d+_\d+$/', $postId) && !is_numeric($postId)) {
            throw FacebookException::validationError('Invalid post ID format');
        }
    }

    /**
     * Returns the insights for the given Facebook page or post.
     *
     * @param string $id The Facebook page or post ID
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> Insights data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or ID is invalid
     */
    public function insights(string $id, array $params = [], ?string $accessToken = null): array
    {
        if (empty(trim($id))) {
            throw FacebookException::validationError('Object ID cannot be empty');
        }
        $endpoint = "{$id}/insights";
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Returns the comments for the given Facebook post.
     *
     * @param string $postId The Facebook post ID
     * @param array<string>|string $fields Specific fields to retrieve
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array<string, mixed> List of comments data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or post ID is invalid
     */
    public function comments(string $postId, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validatePostId($postId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$postId}/comments";
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Add a comment to the given Facebook post.
     *
     * @param string $postId The Facebook post ID
     * @param string $message The comment message
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or parameters are invalid
     */
    public function comment(string $postId, string $message): array
    {
        $this->validatePostId($postId);
        $this->validateCommentMessage($message);
        $endpoint = "{$postId}/comments";
        return $this->post($endpoint, ['message' => $message]);
    }

    /**
     * Deletes a comment.
     *
     * @param string $commentId The comment ID
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function deleteComment(string $commentId): array
    {
        $this->validateCommentId($commentId);
        return $this->delete($commentId);
    }

    /**
     * Validates a comment message.
     *
     * @param string $message
     *
     * @throws FacebookException
     */
    protected function validateCommentMessage(string $message): void
    {
        if (empty(trim($message))) {
            throw FacebookException::validationError('Comment message cannot be empty');
        }

        if (strlen($message) > 8000) {
            throw FacebookException::validationError('Comment message is too long (max 8000 characters)');
        }
    }

    /**
     * Validates a comment ID format and requirements.
     *
     * @param string $commentId The comment ID to validate
     *
     * @throws FacebookException When the comment ID is invalid or malformed
     */
    protected function validateCommentId(string $commentId): void
    {
        if (empty(trim($commentId))) {
            throw FacebookException::validationError('Comment ID cannot be empty');
        }

        if (!preg_match('/^\d+_\d+$/', $commentId) && !is_numeric($commentId)) {
            throw FacebookException::validationError('Invalid comment ID format');
        }
    }

    /**
     * Returns the reactions for the given Facebook post.
     *
     * @param string $postId The Facebook post ID
     * @param array<string>|string $fields Specific fields to retrieve
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array<string, mixed> List of reactions data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or post ID is invalid
     */
    public function reactions(string $postId, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validatePostId($postId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$postId}/reactions";
        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Like a Facebook post.
     *
     * @param string $postId The Facebook post ID
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or post ID is invalid
     */
    public function like(string $postId): array
    {
        $this->validatePostId($postId);
        $endpoint = "{$postId}/likes";
        return $this->post($endpoint);
    }

    /**
     * Unlike a Facebook post.
     *
     * @param string $postId The Facebook post ID
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or post ID is invalid
     */
    public function unlike(string $postId): array
    {
        $this->validatePostId($postId);
        $endpoint = "{$postId}/likes";
        return $this->delete($endpoint);
    }

    /**
     * Uploads media using Facebook's resumable upload API.
     *
     * @param string $pageId The page ID
     * @param string $fileContent The file content as binary data
     * @param string|null $fileName The name of the file (auto-detected if null)
     * @param string|null $mimeType The MIME type of the file (auto-detected if null)
     *
     * @return string Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails or parameters are invalid
     */
    public function uploadMedia(string $pageId, string $fileContent, ?string $fileName = null, ?string $mimeType = null): string
    {
        $this->validatePageId($pageId);

        if (empty($fileContent)) {
            throw FacebookException::validationError('File content cannot be empty');
        }

        if (empty($mimeType)) {
            $mimeType = $this->detectMimeTypeFromContent($fileContent);
        }

        if (empty($fileName)) {
            $fileName = $this->generateFileNameFromMimeType($mimeType);
        }

        $fileSize = strlen($fileContent);
        $uploadSession = $this->startUploadSession($fileName, $fileSize, $mimeType);
        $uploadedFile = $this->uploadFileContent($uploadSession['id'], $fileContent);

        return $uploadedFile['h'];
    }

    /**
     * Starts an upload session with Facebook.
     *
     * @param string $fileName The name of the file
     * @param int $fileSize The size of the file in bytes
     * @param string $mimeType The MIME type of the file
     *
     * @return array<string, mixed> Upload session response
     *
     * @throws FacebookException When the upload session creation fails
     */
    protected function startUploadSession(string $fileName, int $fileSize, string $mimeType): array
    {
        $appId = $this->app->getId();
        $endpoint = "{$appId}/uploads";

        $params = [
            'file_name' => $fileName,
            'file_length' => $fileSize,
            'file_type' => $mimeType
        ];

        return $this->post($endpoint, $params);
    }

    /**
     * Uploads a file to an existing upload session.
     *
     * @param string $uploadSessionId The upload session ID
     * @param string $filePath Path to the local file
     * @param int $fileOffset Offset to resume upload from (default: 0)
     *
     * @return array<string, mixed> File handle response
     *
     * @throws FacebookException When the file upload fails
     */
    protected function uploadFile(string $uploadSessionId, string $filePath, int $fileOffset = 0): array
    {
        $endpoint = $uploadSessionId;

        $fileContent = file_get_contents($filePath, false, null, $fileOffset);

        if ($fileContent === false) {
            throw FacebookException::validationError('Failed to read file: ' . $filePath);
        }

        // Prepare headers
        $headers = [
            'file_offset' => (string)$fileOffset,
            'Content-Type' => 'application/octet-stream'
        ];

        return $this->postBinary($endpoint, $fileContent, $headers);
    }

    /**
     * Uploads file content to an existing upload session.
     *
     * @param string $uploadSessionId The upload session ID
     * @param string $fileContent The file content as binary data
     * @param int $fileOffset Offset to resume upload from (default: 0)
     *
     * @return array<string, mixed> File handle response
     *
     * @throws FacebookException When the file upload fails
     */
    protected function uploadFileContent(string $uploadSessionId, string $fileContent, int $fileOffset = 0): array
    {
        if (empty($uploadSessionId)) {
            throw FacebookException::validationError('Upload session ID cannot be empty');
        }

        if (!str_starts_with($uploadSessionId, 'upload:')) {
            throw FacebookException::validationError('Invalid upload session ID format. Expected format: upload:<SESSION_ID>');
        }

        $endpoint = $uploadSessionId;

        if (empty($fileContent)) {
            throw FacebookException::validationError('File content cannot be empty');
        }

        $headers = [
            'file_offset' => (string)$fileOffset,
            'Content-Type' => 'application/octet-stream'
        ];

        return $this->postBinary($endpoint, $fileContent, $headers);
    }

    /**
     * Detects MIME type from file content using finfo.
     *
     * @param string $fileContent The file content as binary data
     *
     * @return string The detected MIME type
     *
     * @throws FacebookException When MIME type detection fails
     */
    protected function detectMimeTypeFromContent(string $fileContent): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($fileContent);

        if ($mimeType === false) {
            throw FacebookException::validationError('Unable to detect MIME type from file content');
        }

        return $mimeType;
    }

    /**
     * Generates a filename based on MIME type.
     *
     * @param string $mimeType The MIME type
     *
     * @return string Generated filename
     */
    protected function generateFileNameFromMimeType(string $mimeType): string
    {
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/avi' => 'avi',
            'video/mov' => 'mov',
            'video/wmv' => 'wmv',
            'video/flv' => 'flv',
            'video/webm' => 'webm'
        ];

        $extension = $extensions[$mimeType] ?? 'bin';
        $timestamp = time();

        return "upload_{$timestamp}.{$extension}";
    }

    /**
     * Executes a batch request.
     *
     * @param array<array<string, mixed>> $requests Array of request objects
     * @param string|null $accessToken The access token to use
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the batch request fails or is invalid
     */
    public function batch(array $requests, ?string $accessToken = null): array
    {
        if (empty($requests)) {
            throw new FacebookException('Batch requests cannot be empty');
        }

        if (count($requests) > 50) {
            throw new FacebookException('Batch requests cannot exceed 50 requests');
        }

        $batchData = [];
        foreach ($requests as $request) {
            $this->validateBatchRequest($request);
            $batchData[] = $request;
        }

        return $this->post('', ['batch' => json_encode($batchData)], $accessToken);
    }

    /**
     * Gets paginated results with automatic pagination handling.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param array<string, mixed> $params The parameters to send with the request
     * @param int $limit Maximum number of items to retrieve
     * @param string|null $accessToken The access token to use
     *
     * @return array<string, mixed> Paginated data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    public function getPaginated(string $endpoint, array $params = [], int $limit = 100, ?string $accessToken = null): array
    {
        $allData = [];
        $nextUrl = null;
        $retrieved = 0;

        do {
            if ($nextUrl) {
                $response = $this->getFromUrl($nextUrl, $accessToken);
            } else {
                $response = $this->get($endpoint, $params, $accessToken);
            }

            if (isset($response['data'])) {
                $allData = array_merge($allData, $response['data']);
                $retrieved += count($response['data']);
            }

            $nextUrl = $response['paging']['next'] ?? null;
        } while ($nextUrl && $retrieved < $limit);

        return ['data' => array_slice($allData, 0, $limit)];
    }

    /**
     * Validates batch request format and required fields.
     *
     * @param array<string, mixed> $request The batch request to validate
     *
     * @throws FacebookException When the batch request format is invalid
     */
    protected function validateBatchRequest(array $request): void
    {
        if (!isset($request['method']) || !isset($request['relative_url'])) {
            throw FacebookException::validationError('Batch request must contain method and relative_url');
        }

        $allowedMethods = ['GET', 'POST', 'DELETE'];
        if (!in_array(strtoupper($request['method']), $allowedMethods)) {
            throw FacebookException::validationError('Invalid batch request method: ' . $request['method']);
        }
    }

    /**
     * Makes a request to a full URL.
     *
     * @param string $url The full URL
     * @param string|null $accessToken The access token to use
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the URL is invalid or request fails
     */
    protected function getFromUrl(string $url, ?string $accessToken = null): array
    {
        if (empty(trim($url))) {
            throw FacebookException::validationError('URL cannot be empty');
        }

        // Extract endpoint from full URL
        $baseUri = static::BASE_URI . '/' . $this->graphVersion . '/';
        if (strpos($url, $baseUri) === 0) {
            $endpoint = substr($url, strlen($baseUri));
        } else {
            throw FacebookException::validationError('Invalid Facebook Graph API URL');
        }

        return $this->get($endpoint, [], $accessToken);
    }

    /**
     * Gets all pages of results using cursor-based pagination.
     *
     * @param string $endpoint The endpoint to fetch
     * @param array<string, mixed> $params The parameters to send
     * @param string|null $accessToken The access token to use
     * @param int $maxPages Maximum number of pages to fetch (0 = unlimited)
     *
     * @return array<string, mixed> All results combined with pagination metadata
     *
     * @throws FacebookException When the API request fails
     */
    public function getAllPages(string $endpoint, array $params = [], ?string $accessToken = null, int $maxPages = 0): array
    {
        $allData = [];
        $pageCount = 0;
        $nextUrl = null;

        // First request
        $response = $this->get($endpoint, $params, $accessToken);

        do {
            $pageCount++;

            if (isset($response['data'])) {
                $allData = array_merge($allData, $response['data']);
            }

            // Check for next page
            $nextUrl = $response['paging']['next'] ?? null;

            if ($nextUrl && ($maxPages === 0 || $pageCount < $maxPages)) {
                $response = $this->getFromUrl($nextUrl, $accessToken);
            } else {
                break;
            }
        } while ($nextUrl);

        return [
            'data' => $allData,
            'total_pages' => $pageCount,
            'total_items' => count($allData)
        ];
    }

    /**
     * Builds field selection parameter for Graph API requests.
     *
     * @param array<string>|string $fields Array or string of field names to select
     *
     * @return string Comma-separated field list
     */
    public function buildFields(array|string $fields): string
    {
        if (empty($fields)) {
            return '';
        }

        $fieldArray = is_string($fields) ? explode(',', $fields) : $fields;
        return implode(',', array_filter(array_map('trim', $fieldArray)));
    }

    /**
     * Adds field selection to parameters if fields are specified.
     *
     * @param array<string, mixed> $params Existing parameters
     * @param array<string>|string $fields Fields to select
     *
     * @return array<string, mixed> Updated parameters
     */
    protected function addFieldsToParams(array $params, array|string $fields): array
    {
        if (!empty($fields)) {
            $params['fields'] = $this->buildFields($fields);
        }

        return $params;
    }

    /**
     * Adds pagination parameters to the request.
     *
     * @param array<string, mixed> $params Existing parameters
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     * @param string|null $before Cursor for reverse pagination
     *
     * @return array<string, mixed> Updated parameters
     */
    protected function addPaginationToParams(array $params, ?int $limit = null, ?string $after = null, ?string $before = null): array
    {
        if ($limit !== null && $limit > 0) {
            $params['limit'] = min($limit, 100); // Facebook API max limit is usually 100
        }

        if ($after !== null) {
            $params['after'] = $after;
        }

        if ($before !== null) {
            $params['before'] = $before;
        }

        return $params;
    }

    /**
     * Sends a GET request to Graph and returns the result.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    public function get(string $endpoint, array $params = [], ?string $accessToken = null): array
    {
        $accessToken = $accessToken ?: $this->defaultAccessToken;
        return $this->api($endpoint, $params, 'GET', $accessToken);
    }

    /**
     * Sends a POST request to Graph and returns the result.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    public function post(string $endpoint, array $params = [], ?string $accessToken = null): array
    {
        $accessToken = $accessToken ?: $this->defaultAccessToken;
        return $this->api($endpoint, $params, 'POST', $accessToken);
    }

    /**
     * Sends a DELETE request to Graph and returns the result.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param array<string, mixed> $params The parameters to send with the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array<string, mixed> Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    public function delete(string $endpoint, array $params = [], ?string $accessToken = null): array
    {
        $accessToken = $accessToken ?: $this->defaultAccessToken;
        return $this->api($endpoint, $params, 'DELETE', $accessToken);
    }

    /**
     * Gets user's events.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function events(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/events";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Creates a new event.
     *
     * @param string $pageId The page ID to create the event for
     * @param array $eventData The event data
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function createEvent(string $pageId, array $eventData, ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $this->validateEventData($eventData);

        $endpoint = "{$pageId}/events";

        return $this->post($endpoint, $eventData, $accessToken);
    }

    /**
     * Gets user's groups.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function groups(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/groups";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Gets group information.
     *
     * @param string $groupId The group ID
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function group(string $groupId, array $params = [], ?string $accessToken = null): array
    {
        $this->validateGroupId($groupId);

        return $this->get($groupId, $params, $accessToken);
    }

    /**
     * Gets group feed/posts.
     *
     * @param string $groupId The group ID
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function groupFeed(string $groupId, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateGroupId($groupId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$groupId}/feed";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Posts to a group.
     *
     * @param string $groupId The group ID
     * @param array $postData The post data
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function postToGroup(string $groupId, array $postData, ?string $accessToken = null): array
    {
        $this->validateGroupId($groupId);
        $this->validatePostParams($postData);

        $endpoint = "{$groupId}/feed";

        return $this->post($endpoint, $postData, $accessToken);
    }

    /**
     * Gets user's albums.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function albums(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/albums";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Creates a new album.
     *
     * @param string $pageId The page ID to create the album for
     * @param array $albumData The album data
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function createAlbum(string $pageId, array $albumData, ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $this->validateAlbumData($albumData);

        $endpoint = "{$pageId}/albums";

        return $this->post($endpoint, $albumData, $accessToken);
    }

    /**
     * Gets photos from an album.
     *
     * @param string $albumId The album ID
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function albumPhotos(string $albumId, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateAlbumId($albumId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$albumId}/photos";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Gets user's photos.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function photos(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/photos";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Uploads a photo.
     *
     * @param string $pageId The page ID to upload to
     * @param array $params Additional parameters (caption, etc.)
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function uploadPhoto(string $pageId, array $params = [], ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $endpoint = "{$pageId}/photos";

        return $this->post($endpoint, $params, $accessToken);
    }

    /**
     * Gets user's videos.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function videos(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/videos";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Uploads a video.
     *
     * @param string $pageId The page ID to upload to
     * @param array $params Additional parameters (title, description, etc.)
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function uploadVideo(string $pageId, array $params = [], ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $endpoint = "{$pageId}/videos";

        return $this->post($endpoint, $params, $accessToken);
    }

    /**
     * Uploads a photo story.
     *
     * @param string $pageId The page ID to upload photo story to
     * @param array $params Additional parameters (photo, message, etc.)
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function uploadPhotoStory(string $pageId, array $params = [], ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $endpoint = "{$pageId}/photo_stories";

        return $this->post($endpoint, $params, $accessToken);
    }

    /**
     * Uploads a video story.
     *
     * @param string $pageId The page ID to upload video story to
     * @param array $params Additional parameters (video, message, etc.)
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function uploadVideoStory(string $pageId, array $params = [], ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);
        $endpoint = "{$pageId}/video_stories";

        return $this->post($endpoint, $params, $accessToken);
    }

    /**
     * Creates a live video.
     *
     * @param string $pageId The page ID to create live video for
     * @param array $liveVideoData The live video data
     * @param string|null $accessToken The access token to use
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function createLiveVideo(string $pageId, array $liveVideoData = [], ?string $accessToken = null): array
    {
        $this->validatePageId($pageId);

        $endpoint = "{$pageId}/live_videos";

        return $this->post($endpoint, $liveVideoData, $accessToken);
    }

    /**
     * Gets page's live videos.
     *
     * @param string $pageId The page ID
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function liveVideos(string $pageId, array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validatePageId($pageId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$pageId}/live_videos";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Gets user's friends.
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function friends(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/friends";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Gets user's feed (home timeline).
     *
     * @param string $userId The user ID (default: 'me')
     * @param array|string $fields Specific fields to retrieve
     * @param array $params Additional parameters
     * @param string|null $accessToken The access token to use
     * @param int|null $limit Number of items per page
     * @param string|null $after Cursor for pagination
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function feed(string $userId = 'me', array|string $fields = [], array $params = [], ?string $accessToken = null, ?int $limit = null, ?string $after = null): array
    {
        $this->validateUserId($userId);
        $params = $this->addFieldsToParams($params, $fields);
        $params = $this->addPaginationToParams($params, $limit, $after);
        $endpoint = "{$userId}/feed";

        return $this->get($endpoint, $params, $accessToken);
    }

    /**
     * Validates event data.
     *
     * @param array $eventData
     *
     * @throws FacebookException
     */
    protected function validateEventData(array $eventData): void
    {
        if (empty($eventData['name'])) {
            throw FacebookException::validationError('Event name is required');
        }

        if (empty($eventData['start_time'])) {
            throw FacebookException::validationError('Event start time is required');
        }
    }

    /**
     * Validates a group ID.
     *
     * @param string $groupId
     *
     * @throws FacebookException
     */
    protected function validateGroupId(string $groupId): void
    {
        if (empty(trim($groupId))) {
            throw FacebookException::validationError('Group ID cannot be empty');
        }

        if (!is_numeric($groupId) && !preg_match('/^[a-zA-Z0-9._-]+$/', $groupId)) {
            throw FacebookException::validationError('Invalid group ID format');
        }
    }

    /**
     * Validates album data.
     *
     * @param array $albumData
     *
     * @throws FacebookException
     */
    protected function validateAlbumData(array $albumData): void
    {
        if (empty($albumData['name'])) {
            throw FacebookException::validationError('Album name is required');
        }
    }

    /**
     * Validates an album ID.
     *
     * @param string $albumId
     *
     * @throws FacebookException
     */
    protected function validateAlbumId(string $albumId): void
    {
        if (empty(trim($albumId))) {
            throw FacebookException::validationError('Album ID cannot be empty');
        }

        if (!is_numeric($albumId) && !preg_match('/^[a-zA-Z0-9._-]+$/', $albumId)) {
            throw FacebookException::validationError('Invalid album ID format');
        }
    }

    /**
     * Sends a request to Graph and returns the result with retry logic and enhanced error handling.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param array $params The parameters to send with the request
     * @param string $method The HTTP method to use for the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array
     *
     * @throws FacebookException
     */
    protected function api(string $endpoint, array $params = [], string $method = 'GET', ?string $accessToken = null): array
    {
        $this->validateApiRequest($endpoint, $method, $accessToken);

        $attempt = 0;
        $lastException = null;

        while ($attempt <= $this->maxRetryAttempts) {
            try {
                $this->logger->debug('Facebook API request', [
                    'endpoint' => $endpoint,
                    'method' => $method,
                    'attempt' => $attempt + 1
                ]);

                $response = $this->makeRequest($endpoint, $params, $method, $accessToken);
                $this->processRateLimitHeaders($response);

                $data = json_decode((string) $response->getBody(), true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new FacebookException('Invalid JSON response from Facebook API');
                }

                $this->logger->debug('Facebook API response received', [
                    'endpoint' => $endpoint,
                    'status_code' => $response->getStatusCode()
                ]);

                return $data;
            } catch (ConnectException $e) {
                $lastException = new FacebookException('Connection failed: ' . $e->getMessage(), 0, $e);
                $this->logger->warning('Facebook API connection failed', [
                    'endpoint' => $endpoint,
                    'attempt' => $attempt + 1,
                    'error' => $e->getMessage()
                ]);
            } catch (RequestException $e) {
                $lastException = $this->handleRequestException($e);

                // Don't retry on client errors (4xx) except rate limiting
                if ($e->getResponse() && $e->getResponse()->getStatusCode() < 500 && $e->getResponse()->getStatusCode() !== 429) {
                    throw $lastException;
                }
            }

            $attempt++;

            if ($attempt <= $this->maxRetryAttempts) {
                $delay = min(pow(2, $attempt), 30); // Exponential backoff with max 30 seconds
                $this->logger->info('Retrying Facebook API request', [
                    'endpoint' => $endpoint,
                    'attempt' => $attempt + 1,
                    'delay' => $delay
                ]);
                sleep($delay);
            }
        }

        throw $lastException ?: new FacebookException('Unknown error occurred during API request');
    }

    /**
     * Validates API request parameters.
     *
     * @param string $endpoint
     * @param string $method
     * @param string|null $accessToken
     *
     * @throws FacebookException
     */
    protected function validateApiRequest(string $endpoint, string $method, ?string $accessToken): void
    {
        if (empty(trim($endpoint))) {
            throw FacebookException::validationError('API endpoint cannot be empty');
        }

        $allowedMethods = ['GET', 'POST', 'DELETE'];
        if (!in_array(strtoupper($method), $allowedMethods)) {
            throw FacebookException::validationError('Invalid HTTP method: ' . $method);
        }

        if (!$accessToken && !$this->defaultAccessToken) {
            throw FacebookException::authenticationError('Access token is required for API requests');
        }
    }

    /**
     * Makes the actual HTTP request.
     *
     * @param string $endpoint
     * @param array $params
     * @param string $method
     * @param string|null $accessToken
     *
     * @return \Psr\Http\Message\ResponseInterface
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    protected function makeRequest(string $endpoint, array $params, string $method, ?string $accessToken)
    {
        $options = $this->prepareOptions($params, $method);
        $headers = $this->prepareHeaders($accessToken);

        $guzzle = new GuzzleClient([
            'base_uri' => static::BASE_URI . '/' . $this->graphVersion . '/',
            'timeout' => $this->timeout,
            'headers' => $headers,
        ]);

        if (!empty($params) && $method === 'GET') {
            $endpoint .= '?' . Query::build($params);
        }

        return $guzzle->request($method, $endpoint, $options);
    }

    /**
     * Processes rate limit headers from the response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response
     */
    protected function processRateLimitHeaders($response): void
    {
        foreach (static::RATE_LIMIT_HEADERS as $header) {
            if ($response->hasHeader($header)) {
                $usage = json_decode($response->getHeaderLine($header), true);
                if ($usage) {
                    $this->rateLimitUsage[$header] = $usage;

                    // Log warning if approaching rate limits
                    if (isset($usage['call_count']) && isset($usage['total_cputime']) && isset($usage['total_time'])) {
                        $callUsage = ($usage['call_count'] / 100) * 100;
                        $cpuUsage = ($usage['total_cputime'] / 100) * 100;
                        $timeUsage = ($usage['total_time'] / 100) * 100;

                        if ($callUsage > 80 || $cpuUsage > 80 || $timeUsage > 80) {
                            $this->logger->warning('Approaching Facebook API rate limits', [
                                'header' => $header,
                                'usage' => $usage
                            ]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Handles request exceptions with detailed error information.
     *
     * @param RequestException $e
     *
     * @return FacebookException
     */
    protected function handleRequestException(RequestException $e): FacebookException
    {
        $response = $e->getResponse();

        if (!$response) {
            return new FacebookException('Request failed: ' . $e->getMessage(), 0, $e);
        }

        $statusCode = $response->getStatusCode();
        $errorData = json_decode((string) $response->getBody(), true);

        $this->logger->error('Facebook API error', [
            'status_code' => $statusCode,
            'error_data' => $errorData,
            'original_message' => $e->getMessage()
        ]);

        if (isset($errorData['error'])) {
            $exception = FacebookException::fromApiError($errorData['error'], $statusCode, $e);

            // Log detailed error information
            $this->logger->error('Facebook API detailed error', $exception->getErrorSummary());

            return $exception;
        }

        return new FacebookException('HTTP ' . $statusCode . ': ' . $e->getMessage(), $statusCode, $e);
    }

    /**
     * Prepares the options for the request.
     *
     * @param array $params The parameters to send with the request
     * @param string $method The HTTP method to use for the request
     * 
     * @return array
     */
    protected function prepareOptions(array $params, string $method): array
    {
        $options = [];
        if ($method === 'POST') {
            $options['form_params'] = $params;
        }
        return $options;
    }

    /**
     * Sends a POST request with binary data to Facebook API.
     *
     * @param string $endpoint The endpoint to send the request to
     * @param string $binaryData The binary data to upload
     * @param array $headers Additional headers for the request
     * @param string|null $accessToken The access token to use for the request
     *
     * @return array Response data from Facebook Graph API
     *
     * @throws FacebookException When the API request fails
     */
    protected function postBinary(string $endpoint, string $binaryData, array $headers = [], ?string $accessToken = null): array
    {
        $accessToken = $accessToken ?: $this->defaultAccessToken;

        $requestHeaders = $this->prepareHeaders($accessToken);
        $requestHeaders = array_merge($requestHeaders, $headers);

        // For upload session endpoints (upload:<SESSION_ID>), use the full Facebook Graph API URL
        // instead of relying on base_uri concatenation which misinterprets the colon
        if (strpos($endpoint, 'upload:') === 0) {
            $fullUrl = static::BASE_URI . '/' . $this->graphVersion . '/' . $endpoint;
            $guzzle = new GuzzleClient([
                'timeout' => $this->timeout,
                'headers' => $requestHeaders,
            ]);
            $requestEndpoint = $fullUrl;
        } else {
            $guzzle = new GuzzleClient([
                'base_uri' => static::BASE_URI . '/' . $this->graphVersion . '/',
                'timeout' => $this->timeout,
                'headers' => $requestHeaders,
            ]);
            $requestEndpoint = $endpoint;
        }

        $this->logger->debug('Constructing upload URL', [
            'endpoint' => $endpoint,
            'request_endpoint' => $requestEndpoint,
            'is_upload_session' => strpos($endpoint, 'upload:') === 0
        ]);

        try {
            $response = $guzzle->request('POST', $requestEndpoint, [
                'body' => $binaryData
            ]);

            $data = json_decode((string) $response->getBody(), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new FacebookException('Invalid JSON response from Facebook API');
            }

            return $data;
        } catch (RequestException $e) {
            throw $this->handleRequestException($e);
        }
    }

    /**
     * Prepares the headers for the request.
     *
     * @param string|null $accessToken The access token to use for the request
     * 
     * @return array
     */
    protected function prepareHeaders(?string $accessToken): array
    {
        $headers = [
            'Accept' => 'application/json',
        ];

        if ($accessToken) {
            $headers['Authorization'] = "Bearer $accessToken";
        }

        return $headers;
    }
}
