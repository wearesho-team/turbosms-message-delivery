<?php

declare(strict_types=1);

namespace Wearesho\Delivery\TurboSms\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\TurboSms as T;

final class ReportsTest extends TestCase
{
    private function service(MockHandler $handler): T\Service
    {
        return new T\Service(new Client(['handler' => $handler]), new T\Config('token', 'sender'), 'example');
    }

    private function response(array $rows, int $code = 0): Response
    {
        return new Response(200, [], json_encode([
            'response_code' => $code, 'response_result' => $rows,
        ], JSON_THROW_ON_ERROR));
    }

    public function testCommonSenderOrdersResponsesAndSeparatesRepeatedPhones(): void
    {
        $single = $this->response([['phone' => '12025550101', 'message_id' => 's', 'response_code' => 0]]);
        $multi = function ($request) {
            $data = json_decode((string)$request->getBody(), true);
            self::assertCount(2, $data);
            $rows = [];
            foreach (array_reverse($data, true) as $key => $body) {
                $phone = $body['recipients'][0];
                $rows[$key] = ['response_code' => 800, 'response_result' => [
                    ['phone' => $phone, 'message_id' => 'g' . $phone, 'response_code' => 0],
                ]];
            }
            return $this->response($rows);
        };
        $handler = new MockHandler([$single, $multi, clone $single]);
        $repo = new D\History\MemoryRepository();
        $sender = new D\Sender($this->service($handler), $repo);
        $one = new D\Message('Hello', '+12025550101');
        self::assertSame(D\Status::Accepted, $sender->send($one)->status);
        $results = $sender->batch([$one, new D\Message('Hi', '12025550102'), new D\Message('Hi', '12025550101')]);
        foreach (['g+12025550101', 'g12025550102', 's'] as $i => $gateway) {
            self::assertSame($gateway, $results[$i]->submission->gatewayId);
            self::assertNull($repo->get($results[$i]->attemptId)->attempt->recipientKey);
        }
        $wire = json_decode((string)$handler->getLastRequest()->getBody(), true);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $wire['sequence_id']);
        self::assertSame($repo->get($results[2]->attemptId)->requestId, $wire['sequence_id']);
        self::assertCount(0, $handler);
    }

    public function testPlannerLimitsAndEagerValidation(): void
    {
        $http = new MockHandler();
        $client = new Client(['handler' => $http]);
        $adapter = new T\Service($client, new T\Config('key', 'Example'), 'test', 1);
        $one = new D\Message('Hello', '+12025550101');
        $plan = D\Plan::prepare($adapter, [$one, new D\Message('Hi', '+12025550102')]);
        self::assertCount(2, $plan->requests);
        self::assertNotSame($plan->requests[0]->id, $plan->requests[1]->id);
        $raw = $this->service($http);
        $duplicate = new D\Request(
            $raw->scope(),
            'req',
            new D\Attempt('a', $one),
            new D\Attempt('b', new D\Message('Hi', '12025550101')),
        );
        $checks = [
            fn() => $raw->validate($duplicate),
            fn() => new T\Service($client, new T\Config('key', 'Example'), 'test', 0),
            fn() => (new D\Sender($adapter, new D\History\MemoryRepository()))
                ->batch([$one, new D\Message('Hi', '+1 202 555 0101')]),
        ];
        foreach ($checks as $check) {
            try {
                $check();
                self::fail('Invalid input accepted');
            } catch (\InvalidArgumentException) {
                self::assertNull($http->getLastRequest());
            }
        }
    }

    public function testReplayMustMatchAndNeverResends(): void
    {
        $row = ['phone' => '+12025550101', 'response_code' => 0, 'message_id' => '009'];
        $handler = new MockHandler([$this->response([$row], 507), $this->response([$row], 507)]);
        $service = $this->service($handler);
        foreach (['12025550101', '12025550102'] as $i => $phone) {
            $attempt = new D\Attempt('a', new D\Message('Hi', $phone));
            [$result] = $service->submit(new D\Request($service->scope(), "key-$i", $attempt));
            $sent = json_decode((string)$handler->getLastRequest()->getBody(), true);
            self::assertSame("key-$i", $sent['sequence_id']);
            self::assertSame($i ? null : '009', $result->gatewayId);
            self::assertSame($i ? D\SubmissionStatus::Unknown : D\SubmissionStatus::Accepted, $result->status);
        }
        self::assertCount(0, $handler);
    }

    public function testReorderedMixedResponseWithNumericAttemptIds(): void
    {
        $response = $this->response([
            'i_1' => ['response_code' => 803, 'response_result' => [
                ['phone' => '12025550102', 'message_id' => null, 'response_code' => 406],
            ]],
            'i_0' => ['response_code' => 800, 'response_result' => [
                ['phone' => '12025550101', 'message_id' => 'gw', 'response_code' => 0],
            ]],
        ]);
        $handler = new MockHandler([$response]);
        $service = $this->service($handler);
        $results = $service->submit(new D\Request(
            $service->scope(),
            'bulk',
            new D\Attempt('0', new D\Message('Hi', '12025550101')),
            new D\Attempt('1', new D\Message('Hi', '12025550102')),
        ));
        self::assertSame('gw', $results[0]->gatewayId);
        self::assertSame(D\SubmissionStatus::Rejected, $results[1]->status);
        self::assertNull($results[1]->gatewayId);
        $body = json_decode((string)$handler->getLastRequest()->getBody(), true);
        self::assertSame(['i_0', 'i_1'], array_keys($body));
    }

    public function testMalformedMultiResultLeavesEveryAttemptUnknown(): void
    {
        $body = '{"response_code":0,"response_result":"bad"}';
        $service = $this->service(new MockHandler([new Response(200, [], $body)]));
        $items = $service->submit(new D\Request(
            $service->scope(),
            'bulk',
            new D\Attempt('a', new D\Message('Hi', '12025550101')),
            new D\Attempt('b', new D\Message('Hi', '12025550102')),
        ));
        self::assertCount(2, $items);
        foreach ($items as $item) {
            self::assertSame(D\SubmissionStatus::Unknown, $item->status);
            self::assertNull($item->gatewayId);
        }
    }

    public function testPartialPoll(): void
    {
        $handler = new MockHandler([$this->response([
            'bad',
            ['message_id' => 'x', 'response_code' => 414],
            ['message_id' => '01', 'response_code' => 0, 'status' => 'Read', 'channel' => 'viber', 'type' => 'sms'],
        ])]);
        $service = $this->service($handler);
        $a = new D\Reference($service->scope(), '01');
        $b = new D\Reference($service->scope(), 'x');
        $c = new D\Reference($service->scope(), 'y');
        $reports = [];
        try {
            foreach ($service->lookup($a, $b, $c) as $report) {
                $reports[] = $report;
            }
            self::fail('Missing error');
        } catch (D\LookupException $e) {
            self::assertSame([$b, $c], $e->failed);
        }
        self::assertCount(1, $reports);
        self::assertSame(D\DeliveryStatus::Read, $reports[0]->status);
        self::assertSame('viber', $reports[0]->channel);
        self::assertNull($reports[0]->occurredAt);
        $body = json_decode((string)$handler->getLastRequest()->getBody(), true);
        self::assertSame(['01', 'x', 'y'], $body['messages']);
    }

    public function testValidateBeforeIteration(): void
    {
        $s = $this->service(new MockHandler());
        $a = new D\Reference($s->scope(), '1');
        $b = new D\Reference(new D\Scope('turbosms', 'other'), '2');
        foreach ([$a, $b, new D\Reference($s->scope(), clientId: 'x')] as $ref) {
            try {
                $s->lookup($a, $ref);
                self::fail('Validation deferred');
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $attempt = new D\Attempt('a', new D\Message('Hi', '12025550101'));
        $s->submit(new D\Request($s->scope(), str_repeat('x', 41), $attempt));
    }

    public function testHybridCallbackAndAuthentication(): void
    {
        $parser = new T\WebhookParser('example', 'secret', 'user', 'pass');
        $event = [
            'id' => 17, 'signature' => sha1('secret17'), 'type' => 'DLR_VIBER_API',
            'data' => [
                'channel' => 'sms', 'message_id' => 'gw', 'status' => 'DELIVRD',
                'dlr_date' => '2026-01-02 12:00:00', 'error_code' => 0,
            ],
        ];
        $auth = ['Basic ' . base64_encode('user:pass')];
        $headers = ['authorization' => $auth];
        $body = json_encode($event);
        [$r] = $parser->parse($body, $headers);
        self::assertSame('gw', $r->reference->gatewayId);
        self::assertSame('hook:17', $r->eventId);
        self::assertSame('sms', $r->channel);
        self::assertSame(7200, $r->occurredAt->getOffset());
        self::assertSame(D\DeliveryStatus::Delivered, $r->status);
        self::assertTrue($r->equals($parser->parse(json_encode($event + ['try' => 2]), $headers)[0]));
        foreach ([[], $headers + ['Authorization' => $auth], ['authorization' => ['wrong']]] as $bad) {
            try {
                $parser->parse($body, $bad);
                self::fail('Invalid credentials');
            } catch (D\AuthenticationException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        $event['id']++;
        $this->expectException(D\AuthenticationException::class);
        $parser->parse(json_encode($event), $headers);
    }
}
