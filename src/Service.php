<?php

declare(strict_types=1);

namespace Wearesho\Delivery\TurboSms;

use GuzzleHttp;
use Wearesho\Delivery as D;

class Service implements D\RequestPlannerInterface, D\StatusProviderInterface
{
    public const NAME = 'turbosms';

    public const CHANNEL_SMS = 'sms';
    public const CHANNEL_VIBER = 'viber';

    private const BASE_URL = 'https://api.turbosms.ua/';

    private const ENDPOINT_USER_BALANCE = 'user/balance.json';
    private const ENDPOINT_MESSAGE_SEND = 'message/send.json';
    private const ENDPOINT_MESSAGE_SEND_MULTI = 'message/sendmulti.json';

    private static array $availableChannels = [
        self::CHANNEL_SMS,
        self::CHANNEL_VIBER,
    ];

    public function __construct(
        private readonly GuzzleHttp\ClientInterface $client,
        private readonly ConfigInterface $config,
        string $account,
        private readonly int $maxBatch = 100,
    ) {
        $this->scope = new D\Scope(self::NAME, $account);
        if ($maxBatch < 1) {
            throw new \InvalidArgumentException('Invalid batch limit');
        }
    }

    private readonly D\Scope $scope;

    public static function instance(string $account): self
    {
        return new self(new GuzzleHttp\Client(), new EnvironmentConfig(), $account);
    }

    public function scope(): D\Scope
    {
        return $this->scope;
    }

    /**
     * @throws D\Exception
     */
    public function balance(): D\BalanceInterface
    {
        $response = BalanceResponse::parse(
            $this->request(self::ENDPOINT_USER_BALANCE)
        );
        if (!$response->isSuccess()) {
            throw new Exception($response->status, $response->code);
        }
        return $response;
    }

    public function planRequests(array $attempts): array
    {
        $requests = $chunk = $phones = [];
        foreach ($attempts as $attempt) {
            $digits = ltrim($attempt->message->getRecipient(), '+');
            if (count($chunk) === $this->maxBatch || isset($phones[$digits])) {
                $requests[] = new D\Request($this->scope, D\Plan::id(), ...$chunk);
                $chunk = $phones = [];
            }
            $chunk[] = $attempt;
            $phones[$digits] = true;
        }
        if ($chunk) {
            $requests[] = new D\Request($this->scope, D\Plan::id(), ...$chunk);
        }
        return $requests;
    }

    public function validate(D\Request $request): void
    {
        $this->payload($request);
    }

    private function payload(D\Request $request): array
    {
        $this->scope->assertMatches($request->scope);
        $single = count($request->attempts) === 1;
        if (
            count($request->attempts) > $this->maxBatch
            || ($single && !preg_match('/^[a-zA-Z0-9._-]{1,40}$/D', $request->id))
        ) {
            throw new \InvalidArgumentException('Check request size and sequence ID');
        }
        $items = $phones = [];
        foreach ($request->attempts as $attempt) {
            if ($attempt->recipientKey !== null) {
                throw new \InvalidArgumentException('TurboSMS reports use the gateway ID');
            }
            $data = $this->getRequestBody($attempt->message);
            if ($single) {
                return ['sequence_id' => $request->id] + $data;
            }
            $digits = ltrim($attempt->message->getRecipient(), '+');
            if (isset($phones[$digits])) {
                throw new \InvalidArgumentException('Duplicate recipient in one wire request');
            }
            $phones[$digits] = true;
            $items['i_' . $attempt->id] = $data;
        }
        return $items;
    }

    public function submit(D\Request $request): array
    {
        $single = count($request->attempts) === 1;
        $endpoint = $single ? self::ENDPOINT_MESSAGE_SEND : self::ENDPOINT_MESSAGE_SEND_MULTI;
        $response = Wire::decode($this->request($endpoint, $this->payload($request)));
        $results = [];
        foreach ($request->attempts as $attempt) {
            $item = $single ? $response : [];
            if (
                !$single && is_array($response['response_result'] ?? null)
                && in_array($response['response_code'] ?? null, [0, 804, 805], true)
            ) {
                $item = $response['response_result']['i_' . $attempt->id] ?? [];
            }
            $results[] = $this->result($attempt, is_array($item) ? $item : [], $single);
        }
        return $results;
    }

    private function result(D\Attempt $attempt, array $response, bool $single): D\SubmissionResult
    {
        $unknown = new D\SubmissionResult($attempt->id, D\SubmissionStatus::Unknown);
        $rows = $response['response_result'] ?? null;
        $code = $response['response_code'] ?? null;
        if (!is_int($code) || !is_array($rows) || count($rows) !== 1 || !is_array($row = reset($rows))) {
            return $unknown;
        }

        // Even a replay must identify the original recipient unambiguously.
        $key = array_is_list($rows) ? null : (string)array_key_first($rows);
        $phone = Wire::id($row['phone'] ?? $key);
        $expected = ltrim($attempt->message->getRecipient(), '+');
        if (
            $phone === null || ltrim($phone, '+') !== $expected
            || ($key !== null && ltrim($key, '+') !== $expected)
            || ($code === 507 && !$single)
        ) {
            return $unknown;
        }
        $detail = $row['response_code'] ?? null;
        $reason = Report::reason($row['response_status'] ?? null);
        $id = Wire::id($row['message_id'] ?? null);
        if (
            $id !== null && in_array($code, [0, 800, 801, 802, 803, 507], true)
            && ($detail === 0 || (!array_key_exists('response_code', $row) && $key !== null && $reason === 'OK'))
        ) {
            return new D\SubmissionResult($attempt->id, D\SubmissionStatus::Accepted, $id, $reason);
        }
        if (
            array_key_exists('message_id', $row) && $row['message_id'] === null
            && is_int($detail) && $detail > 0 && $detail < 500 && $detail !== 1
        ) {
            return new D\SubmissionResult($attempt->id, D\SubmissionStatus::Rejected, null, $reason);
        }
        return new D\SubmissionResult($attempt->id, D\SubmissionStatus::Unknown, $id, $reason);
    }

    public function lookup(D\Reference ...$references): iterable
    {
        if (count($references) > $this->maxBatch) {
            throw new \InvalidArgumentException('Status request exceeds batch limit');
        }
        $index = [];
        foreach ($references as $ref) {
            $this->scope->assertMatches($ref->scope);
            if ($ref->gatewayId === null || isset($index[$ref->gatewayId]) || $ref->recipientKey !== null) {
                throw new \InvalidArgumentException('Expected unique gateway IDs without receiver keys');
            }
            $index[$ref->gatewayId] = $ref;
        }
        return $index ? $this->reports($index) : [];
    }

    private function reports(array $index): iterable
    {
        try {
            $response = Wire::decode($this->request('message/status.json', [
                'messages' => array_column($index, 'gatewayId'),
            ]));
        } catch (D\Exception $error) {
            throw new D\LookupException(array_values($index), previous: $error);
        }
        $rows = $response['response_result'] ?? null;
        if (($response['response_code'] ?? null) !== 0 || !is_array($rows)) {
            throw new D\LookupException(array_values($index));
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = Wire::id($row['message_id'] ?? null);
            if ($id !== null && isset($index[$id])) {
                $items[$id] = array_key_exists($id, $items) ? null : $row;
            }
        }
        $failed = [];
        foreach ($index as $id => $ref) {
            $item = $items[$id] ?? [];
            if (($item['response_code'] ?? null) !== 0) {
                $failed[] = $ref;
                continue;
            }
            try {
                $report = Report::poll($this->scope, $item);
            } catch (D\Exception) {
                $failed[] = $ref;
                continue;
            }
            yield $report;
        }
        if ($failed) {
            throw new D\LookupException($failed);
        }
    }

    protected function getRequestBody(D\MessageInterface $message): array
    {
        $senderName = $this->config->getSenderName();
        $channels = [static::CHANNEL_SMS];

        $messageSenderName = D\Options::get($message, D\Options::SENDER_NAME);
        if ($messageSenderName !== null && (!is_string($messageSenderName) || trim($messageSenderName) === '')) {
            throw new \InvalidArgumentException('Invalid sender override');
        }
        if ($messageSenderName !== null) {
            $senderName = $messageSenderName;
        }
        $messageChannel = D\Options::get($message, D\Options::CHANNEL);
        if ($messageChannel !== null) {
            if (!is_array($messageChannel) && !is_string($messageChannel)) {
                throw new \InvalidArgumentException('Invalid channel');
            }
            $channels = $this->validateChannelName($messageChannel);
        }
        if (
            !is_string($senderName) || trim($senderName) === '' || trim($message->getText()) === ''
            || !preg_match('/^\+?[1-9]\d{6,14}$/D', $message->getRecipient())
            || !$channels || count(array_unique($channels)) !== count($channels)
        ) {
            throw new \InvalidArgumentException('Invalid recipient, sender, text or channel');
        }
        $requestMessage = [
            'sender' => $senderName,
            'text' => $message->getText(),
        ];
        $request = [
            'recipients' => [
                $message->getRecipient(),
            ],
        ];
        foreach ($channels as $channel) {
            $request[$channel] = $requestMessage;
        }
        if (in_array(self::CHANNEL_VIBER, $channels)) {
            // Apply Viber-specific sender name
            if ($messageSenderName === null) {
                $viberSenderName = $this->config->getViberSenderName();
                if (!empty($viberSenderName)) {
                    $request[self::CHANNEL_VIBER]['sender'] = $viberSenderName;
                }
            }

            $viberOptions = $this->mapViberRequestOptions($message);
            if (!empty($viberOptions)) {
                $request[self::CHANNEL_VIBER] = array_merge($request[self::CHANNEL_VIBER], $viberOptions);
            }
        }

        return $request;
    }

    protected function request(string $endpoint, ?array $data = null): string
    {
        $requestOptions = [
            GuzzleHttp\RequestOptions::HEADERS => [
                'Authorization' => 'Basic ' . $this->config->getHttpToken(),
            ]
        ];
        if (!empty($data)) {
            $requestOptions[GuzzleHttp\RequestOptions::JSON] = $data;
        }

        try {
            $response = $this->client->request(
                'POST',
                static::BASE_URL . rtrim($endpoint, '/'),
                $requestOptions
            );
        } catch (GuzzleHttp\Exception\GuzzleException $e) {
            throw new D\Exception($e->getMessage(), $e->getCode(), $e);
        }

        return $response->getBody()->__toString();
    }

    protected function validateChannelName(string|array $value): array
    {
        foreach ((array)$value as $channelName) {
            if (!in_array($channelName, self::$availableChannels, true)) {
                throw new \InvalidArgumentException('Unsupported channel');
            }
        }

        return (array)$value;
    }

    protected function mapViberRequestOptions(D\MessageInterface $message): array
    {
        $options = [];
        foreach (ViberOptions::cases() as $viberOption) {
            $optionValue = D\Options::get($message, $viberOption->value);
            if ($optionValue === null || $optionValue === '') {
                continue;
            }
            $valid = match ($viberOption) {
                ViberOptions::IS_TRANSACTIONAL => is_bool($optionValue) || in_array($optionValue, [0, 1], true),
                default => is_string($optionValue) && trim($optionValue) !== '',
            };
            if (!$valid) {
                throw new \InvalidArgumentException('Invalid Viber option');
            }
            $options[$viberOption->getRequestParameter()] = $optionValue;
        }
        return $options;
    }
}
