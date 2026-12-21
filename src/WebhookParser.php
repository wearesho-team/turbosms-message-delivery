<?php

declare(strict_types=1);

namespace Wearesho\Delivery\TurboSms;

use Wearesho\Delivery as D;

/** The host must enforce HTTPS on the trusted callback route. */
final readonly class WebhookParser implements D\WebhookParserInterface
{
    private D\Scope $scope;
    private string $authorization;

    public function __construct(
        string $account,
        #[\SensitiveParameter] private string $secret,
        string $username,
        #[\SensitiveParameter] string $password,
    ) {
        if (trim($secret) === '' || trim($username) === '' || trim($password) === '' || str_contains($username, ':')) {
            throw new \InvalidArgumentException('Expected webhook secret and HTTP Basic credentials');
        }
        $this->scope = new D\Scope(Service::NAME, $account);
        $this->authorization = 'Basic ' . base64_encode($username . ':' . $password);
    }

    public function scope(): D\Scope
    {
        return $this->scope;
    }

    public function parse(string $body, array $headers): array
    {
        if (!hash_equals($this->authorization, Wire::header($headers, 'Authorization'))) {
            throw new D\AuthenticationException('Invalid callback credentials');
        }
        $event = Wire::decode($body);
        $id = Wire::id($event['id'] ?? null);
        $signature = $event['signature'] ?? null;
        if ($id === null || !is_string($signature) || !hash_equals(sha1($this->secret . $id), $signature)) {
            throw new D\AuthenticationException('Invalid event signature');
        }
        return [Report::hook($this->scope, $event)];
    }
}
