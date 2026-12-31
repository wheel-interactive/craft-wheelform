<?php

namespace wheelform\tests\Support;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;

/**
 * A browser session: keeps the cookies and the CSRF token
 */
class Client
{
    public const PASSWORD = 'wheelform-test-1';

    public Guzzle $http;

    private CookieJar $cookies;

    private ?string $token = null;

    public function __construct()
    {
        $this->cookies = new CookieJar();
        $this->http = new Guzzle([
            'base_uri' => getenv('SITE_URL') ?: 'http://127.0.0.1:8899',
            'cookies' => $this->cookies,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    public static function login(string $username): self
    {
        $client = new self();
        $client->http->get('/admin/login');
        $response = $client->http->post('/admin/actions/users/login', [
            'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $client->token()],
            'form_params' => ['loginName' => $username, 'password' => self::PASSWORD],
        ]);
        // The token changes when the user logs in
        $client->token = null;
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("Could not log in $username: " . $response->getBody());
        }

        return $client;
    }

    public function get(string $path, array $query = [], array $headers = []): ResponseInterface
    {
        return $this->http->get($path, ['headers' => $headers] + ($query ? ['query' => $query] : []));
    }

    public function json(string $path, array $data): ResponseInterface
    {
        return $this->http->post($path, [
            'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $this->token()],
            'json' => $data,
        ]);
    }

    public function form(string $path, array $data, array $headers = ['Accept' => 'application/json']): ResponseInterface
    {
        return $this->http->post($path, [
            'headers' => $headers + ['X-CSRF-Token' => $this->token()],
            'form_params' => $data,
        ]);
    }

    /**
     * Opens a page with the form on it, fills it in and submits it
     * @param array<string, array{0: string, 1: string}> $files name => [filename, contents]
     */
    public function submit(int $formId, array $values, array $files = [], bool $ajax = true, array $without = [], string $query = ''): ResponseInterface
    {
        $page = (string) $this->http->get("/wf-test?form=$formId")->getBody();
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $page, $matches, PREG_SET_ORDER);
        $data = [];
        foreach ($matches as $match) {
            $data[html_entity_decode($match[1])] = html_entity_decode($match[2]);
        }
        $data = array_diff_key($data, array_flip($without));

        $parts = [];
        foreach ($values + $data as $name => $value) {
            foreach ((array) $value as $item) {
                $parts[] = ['name' => $name . (is_array($value) ? '[]' : ''), 'contents' => (string) $item];
            }
        }
        foreach ($files as $name => [$filename, $contents]) {
            $parts[] = ['name' => $name, 'filename' => $filename, 'contents' => $contents];
        }

        return $this->http->post("/wf-test?form=$formId$query", [
            'headers' => $ajax ? ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'] : [],
            'multipart' => $parts,
        ]);
    }

    public function token(): string
    {
        if ($this->token === null) {
            $response = $this->http->get('/admin/actions/users/session-info', ['headers' => ['Accept' => 'application/json']]);
            $this->token = json_decode((string) $response->getBody(), true)['csrfTokenValue'];
        }

        return $this->token;
    }
}
