<?php

namespace Jerry4Rahul\FacebookGraphSdk;

use GuzzleHttp\Client;

class OAuth2Client
{
    /**
     * @const string The base authorization URL.
     */
    const BASE_AUTHORIZATION_URL = 'https://www.facebook.com';

    /**
     * The Facebook App entity.
     *
     * @var FacebookApp
     */
    protected $app;

    /**
     * The Guzzle client.
     *
     * @var \GuzzleHttp\Client
     */
    protected $client;

    /**
     * @param FacebookApp $app
     */
    public function __construct(FacebookApp $app)
    {
        $this->app = $app;
        $this->client = new Client([
            'base_uri' => 'https://graph.facebook.com/',
        ]);
    }

    /**
     * Generates an authorization URL to begin the process of authenticating a user.
     *
     * @param string $redirectUrl The callback URL to redirect to.
     * @param string $state       The CSPRNG-generated CSRF value.
     * @param array|string $scope       An array of permissions to request.
     * @param string $separator   The separator to use in http_build_query().
     *
     * @return string
     */
    public function getAuthorizationUrl(string $redirectUrl, string $state, array|string $scope = [], string $separator = '&'): string
    {
        if (is_array($scope)) {
            $scope = implode(',', $scope);
        }

        $params = [
            'client_id' => $this->app->getId(),
            'state' => $state,
            'response_type' => 'code',
            'redirect_uri' => $redirectUrl,
            'scope' => $scope,
        ];

        return static::BASE_AUTHORIZATION_URL . '/dialog/oauth?' . http_build_query($params, '', $separator);
    }

    /**
     * Get a valid access token from a code.
     *
     * @param string $code
     * @param string $redirectUri
     *
     * @return array
     *
     * @throws FacebookException
     */
    public function getAccessTokenFromCode($code, $redirectUri = ''): array
    {
        try {
            $params = array_merge([
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
            ], $this->getClientParams());

            $response = $this->client->post('oauth/access_token', [
                'form_params' => $params,
            ]);

            $data = json_decode($response->getBody(), true);

            if (!isset($data['access_token'])) {
                throw FacebookException::authenticationError('Access token was not returned from Graph.');
            }

            return $data;
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $response = $e->getResponse();
            if ($response) {
                $errorData = json_decode($response->getBody(), true);
                if (isset($errorData['error'])) {
                    throw FacebookException::fromApiError($errorData['error'], $response->getStatusCode(), $e);
                }
            }

            throw FacebookException::authenticationError('OAuth token exchange failed: ' . $e->getMessage(), $e);
        } catch (\Exception $e) {
            throw FacebookException::authenticationError('OAuth token exchange failed: ' . $e->getMessage(), $e);
        }
    }

    /**
     * Returns the client_* params for OAuth requests.
     *
     * @return array
     */
    protected function getClientParams(): array
    {
        return [
            'client_id' => $this->app->getId(),
            'client_secret' => $this->app->getSecret(),
        ];
    }
}
