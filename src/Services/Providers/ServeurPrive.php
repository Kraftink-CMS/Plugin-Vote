<?php

namespace KraftInk\Plugins\Vote\Services\Providers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use KraftInk\Plugins\Vote\Contracts\VoteProvider;
use KraftInk\Plugins\Vote\Data\ProviderChallenge;
use KraftInk\Plugins\Vote\Data\VoteContext;
use KraftInk\Plugins\Vote\Data\VoteProof;
use KraftInk\Plugins\Vote\Services\ChallengePayload;

class ServeurPrive extends HttpProvider implements VoteProvider
{
    public function __construct(
        private readonly string $identifier,
        private readonly string $label,
        private readonly string $domain,
        private readonly string $pathPrefix,
        private readonly int $cooldownMinutes,
    ) {}

    public function id(): string
    {
        return $this->identifier;
    }

    public function name(): string
    {
        return $this->label;
    }

    public function games(): array
    {
        return [];
    }

    public function mode(): string
    {
        return 'poll';
    }

    public function exampleVoteUrl(): string
    {
        return 'https://'.$this->domain.$this->pathPrefix.'/minecraft/example/vote';
    }

    public function minimumCooldown(): int
    {
        return $this->cooldownMinutes;
    }

    public function fields(): array
    {
        return [
            'server_token' => [
                'type' => 'secret',
                'label' => 'vote::messages.verification.server_token',
                'rules' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{8,200}$/D'],
            ],
        ];
    }

    public function validUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH) ?? '';

        return $this->httpsHost($url, [$this->domain, 'www.'.$this->domain]) &&
            preg_match('~^'.$this->pathPrefix.'/[a-z0-9-]+/[a-z0-9-]+/vote/?$~D', $path) === 1 &&
            parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    protected function apiHosts(): array
    {
        return [$this->domain];
    }

    private function serverApiUrl(object $site): string
    {
        if (!$this->validUrl($site->url)) {
            throw ValidationException::withMessages(['vote' => __('vote::messages.verification.destination_invalid')]);
        }
        $config = $this->configuration($site);

        return 'https://'.$this->domain.'/api/v2/servers/'.rawurlencode($config['server_token']);
    }

    public function prepare(object $site, VoteContext $context): ProviderChallenge
    {
        $serverUrl = $this->serverApiUrl($site);
        $details = $this->resource($this->request('GET', $serverUrl), 'server');
        $useOtp = $details['use_otp'] ?? null;
        $voteUrl = $details['urls']['vote_page'] ?? null;
        $this->assertConfirmed(
            is_bool($useOtp) &&
                is_string($voteUrl) &&
                $this->validUrl($voteUrl) &&
                rtrim(parse_url($voteUrl, PHP_URL_PATH), '/') === rtrim(parse_url($site->url, PHP_URL_PATH), '/'),
        );
        $url = rtrim($voteUrl, '/').'/'.rawurlencode($context->player);
        if (!$useOtp) {
            return new ProviderChallenge($url);
        }
        $otp = $this->resource($this->request('POST', $serverUrl.'/otp'), 'otp', 201);
        $token = $otp['token'] ?? null;
        $expiresIn = $otp['expires_in_seconds'] ?? null;
        $this->assertConfirmed(
            is_string($token) &&
                (bool) preg_match('/^[a-zA-Z0-9_-]{8,200}$/D', $token) &&
                is_int($expiresIn) && $expiresIn > 0,
        );

        return new ProviderChallenge($url.'?'.http_build_query(['token' => $token]), $token, $expiresIn, $token);
    }

    public function verify(object $site, object $challenge): VoteProof
    {
        $serverUrl = $this->serverApiUrl($site);
        $token = ChallengePayload::token($challenge);
        $ip = $token === null ? Crypt::decryptString($challenge->ip_address) : null;
        $this->assertConfirmed($token !== null || filter_var($ip, FILTER_VALIDATE_IP) !== false);
        $identifier = $token !== null ? 'otp/'.rawurlencode($token) : rawurlencode($ip);
        $url = $serverUrl.'/votes/'.$identifier;
        $vote = $this->resource($this->request('GET', $url), 'vote');
        $time = $vote['voted_at'] ?? null;
        $this->assertConfirmed(
            is_int($time) &&
                $time > 0 &&
                $time <= time() + 120 &&
                $time >= strtotime($challenge->created_at) - 60,
        );
        if ($token === null) {
            $matchedIp = false;
            foreach (['ipv4', 'ipv6'] as $field) {
                $address = $vote[$field] ?? null;
                $matchedIp =
                    $matchedIp ||
                    (is_string($address) &&
                        filter_var($address, FILTER_VALIDATE_IP) !== false &&
                        inet_pton($address) === inet_pton($ip));
            }
            $username = $vote['username'] ?? null;
            $this->assertConfirmed(
                $matchedIp && is_string($username) && strcasecmp($username, $challenge->player_name) === 0,
            );
        }

        return new VoteProof('sp:'.hash('sha256', $token ?? 'ip:'.bin2hex(inet_pton($ip)).':'.$time), $time);
    }

    private function resource(Response $response, string $key, int $status = 200): array
    {
        if ($response->notFound() && $response->json('errors.0.code') === 'server_not_found') {
            throw ValidationException::withMessages(['vote' => __('vote::messages.verification.configuration_invalid')]);
        }
        $resource = $response->json($key);
        $this->assertConfirmed($response->status() === $status && is_array($resource));

        return $resource;
    }
}
