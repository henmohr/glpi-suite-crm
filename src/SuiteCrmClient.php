<?php

namespace GlpiPlugin\Suitecrm;

use RuntimeException;

final class SuiteCrmClient
{
    private array $config;
    private ?string $accessToken = null;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function testConnection(): void
    {
        $this->authenticate();
        $this->request('GET', '/Api/V8/current-user');
    }

    public function upsertCase(array $payload, ?string $caseId = null): array
    {
        $data = [
            'type' => 'Cases',
            'attributes' => $payload['attributes'],
        ];
        if ($caseId !== null && $caseId !== '') {
            $data['id'] = $caseId;
        }

        $response = $this->request($caseId ? 'PATCH' : 'POST', '/Api/V8/module', ['data' => $data]);
        $resultId = (string) ($response['data']['id'] ?? $caseId ?? '');
        if ($resultId === '') {
            throw new RuntimeException('SuiteCRM não retornou o ID do Case.');
        }

        $contactId = null;
        if (!empty($this->config['sync_requester']) && !empty($payload['requester']['email'])) {
            $contactId = $this->findContactByEmail((string) $payload['requester']['email']);
            if ($contactId !== null) {
                $this->linkContact($resultId, $contactId);
            }
        }

        return ['case_id' => $resultId, 'contact_id' => $contactId];
    }

    public function findContactByEmail(string $email): ?string
    {
        $query = http_build_query([
            'filter' => ['email' => ['eq' => $email]],
            'page' => ['size' => 1],
        ]);
        $response = $this->request('GET', '/Api/V8/module/Contacts?' . $query);
        return isset($response['data'][0]['id']) ? (string) $response['data'][0]['id'] : null;
    }

    private function linkContact(string $caseId, string $contactId): void
    {
        $this->request(
            'POST',
            '/Api/V8/module/Cases/' . rawurlencode($caseId) . '/relationships/contacts',
            ['data' => ['type' => 'Contacts', 'id' => $contactId]],
            [200, 201, 409]
        );
    }

    private function authenticate(): void
    {
        foreach (['suitecrm_url', 'client_id', 'client_secret'] as $key) {
            if (empty($this->config[$key])) {
                throw new RuntimeException("Configuração obrigatória ausente: $key");
            }
        }

        $response = $this->rawRequest(
            'POST',
            '/Api/access_token',
            [
                'grant_type' => 'client_credentials',
                'client_id' => $this->config['client_id'],
                'client_secret' => $this->config['client_secret'],
            ],
            false,
            [200]
        );
        $this->accessToken = $response['access_token'] ?? null;
        if (!$this->accessToken) {
            throw new RuntimeException('SuiteCRM não retornou um access_token.');
        }
    }

    private function request(string $method, string $path, ?array $body = null, array $accepted = [200, 201]): array
    {
        if ($this->accessToken === null) {
            $this->authenticate();
        }
        return $this->rawRequest($method, $path, $body, true, $accepted);
    }

    private function rawRequest(
        string $method,
        string $path,
        ?array $body,
        bool $authenticated,
        array $accepted
    ): array {
        $handle = curl_init($this->config['suitecrm_url'] . $path);
        $headers = ['Accept: application/vnd.api+json'];
        if ($authenticated) {
            $headers[] = 'Authorization: Bearer ' . $this->accessToken;
            $headers[] = 'Content-Type: application/vnd.api+json';
        } else {
            $headers[] = 'Content-Type: application/json';
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => !empty($this->config['verify_tls']),
            CURLOPT_SSL_VERIFYHOST => !empty($this->config['verify_tls']) ? 2 : 0,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }

        $raw = curl_exec($handle);
        if ($raw === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException('Erro de conexão com SuiteCRM: ' . $error);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $decoded = $raw !== '' ? json_decode($raw, true) : [];
        if (!in_array($status, $accepted, true)) {
            $detail = $decoded['errors'][0]['detail'] ?? $decoded['message'] ?? mb_substr($raw, 0, 500);
            throw new RuntimeException("SuiteCRM respondeu HTTP $status: $detail");
        }

        return is_array($decoded) ? $decoded : [];
    }
}
