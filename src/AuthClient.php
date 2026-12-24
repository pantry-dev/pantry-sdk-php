<?php
declare(strict_types=1);

namespace Pantry;

class AuthClient
{
    private HttpClient $http;

    public function __construct(HttpClient $http)
    {
        $this->http = $http;
    }

    private function url(string $path): string
    {
        return $this->http->projectURL('auth', $path);
    }

    private function emit($payload): void
    {
        if ($this->http->onToken !== null) {
            ($this->http->onToken)([
                'accessToken' => $payload['access_token'] ?? null,
                'refreshToken' => $payload['refresh_token'] ?? null,
                'user' => $payload['user'] ?? null,
            ]);
        }
    }

    private function tokens(string $path, array $body): array
    {
        $data = $this->http->request('POST', $this->url($path), $body);
        $this->emit($data);
        return is_array($data) ? $data : [];
    }

    public function signUp(array $input): array
    {
        return $this->tokens('/signup', $input);
    }

    public function signIn(string $email, string $password): array
    {
        return $this->tokens('/login', ['email' => $email, 'password' => $password]);
    }

    public function signOut(): void
    {
        $this->http->request('POST', $this->url('/logout'));
    }

    public function getUser(): ?array
    {
        $data = $this->http->request('GET', $this->url('/me'));
        return $data['user'] ?? null;
    }

    public function refresh(string $refreshToken): array
    {
        return $this->tokens('/refresh', ['refresh_token' => $refreshToken]);
    }

    public function requestPasswordReset(string $email): void
    {
        $this->http->request('POST', $this->url('/password-reset/request'), ['email' => $email]);
    }

    public function resetPassword(string $token, string $newPassword): void
    {
        $this->http->request('POST', $this->url('/password-reset'), ['token' => $token, 'new_password' => $newPassword]);
    }

    public function changePassword(string $currentPassword, string $newPassword): void
    {
        $this->http->request('POST', $this->url('/password'), ['current_password' => $currentPassword, 'new_password' => $newPassword]);
    }

    public function verifyEmail(string $token): ?array
    {
        $data = $this->http->request('POST', $this->url('/verify-email'), ['token' => $token]);
        return $data['user'] ?? null;
    }

    public function resendVerification(string $email): void
    {
        $this->http->request('POST', $this->url('/verify-email/resend'), ['email' => $email]);
    }

    public function requestMagicLink(string $email): void
    {
        $this->http->request('POST', $this->url('/magic-link/request'), ['email' => $email]);
    }

    public function magicLink(string $token): array
    {
        return $this->tokens('/magic-link', ['token' => $token]);
    }

    public function providers(): array
    {
        $data = $this->http->request('GET', $this->url('/oauth/providers'));
        return $data['providers'] ?? [];
    }

    /** URL that starts an OAuth round trip; redirect the browser there. */
    public function oauthStartURL(string $provider): string
    {
        return $this->url('/oauth/' . rawurlencode($provider) . '/start');
    }
}
