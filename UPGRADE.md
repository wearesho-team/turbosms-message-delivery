# TurboSMS 5.0 migration

This draft targets [message-delivery 3.0](https://github.com/wearesho-team/message-delivery/pull/15) on PHP 8.4+.
The draft pins the reviewed commit for tests. Replace the pin with `^3.0` and refresh the lock before release.
Upgrade all consumers of the core interfaces together. Keep the previous adapter major for core 2.x.

## Ordinary SMS

Configure the provider and durable repository in the application container.
Bind `D\SenderInterface` to `$sender`. The caller needs only messages.

```php
use Wearesho\Delivery as D;

$adapter = new D\TurboSms\Service($client, $config, 'example');
$sender = new D\Sender($adapter, $repository);

$result = $sender->send(new D\Message('Hello', '+12025550101'));
$results = $sender->batch([$message1, $message2]);
$stage = $result->status->stage();
$latest = $repository->get($result->attemptId)?->status();
```

The planner splits at `maxBatch` or before a repeated recipient. It uses
32-character sequence IDs for single sends and attempt keys for multi-send.
Use international digits with an optional leading plus.

Results follow input order. Admission, submission and delivery are distinct.
Use `$latest?->isDelivered()` to recognize Delivered or Read. Verify scope and
access before exposing history. On `D\SubmissionInterrupted`, inspect recorded
attempts by ID. Never automatically repeat a send or batch.

## Low-level transport

Use one `submit()` per prepared wire request for caller-owned IDs.
Choose a stable non-secret account alias. Allocate unique attempt IDs before claim.
Use the history decorator with a durable repository. Direct submissions bypass history.
Only `isAccepted()` confirms intake. Check `$repository->get($id)->status()->isDelivered()` for delivery.
Never retry a timeout or unknown outcome automatically.

## Submission and status

```php
use Wearesho\Delivery as D;
use Wearesho\Delivery\TurboSms;

$adapter = new TurboSms\Service($client, $config, 'example');
$sender = new D\History\Service($adapter, $repository);
$options = [D\Options::CHANNEL => ['viber', 'sms']];
$message = new D\Message('Hi', '+12025550101', $options);
[$result] = $sender->submit(new D\Request($adapter->scope(), 'req-1', new D\Attempt('a', $message)));
if ($result->gatewayId !== null) {
    $reference = new D\Reference($adapter->scope(), $result->gatewayId);
    try {
        foreach ($adapter->lookup($reference) as $receipt) {
            $repository->apply($receipt);
        }
    } catch (D\LookupException $error) {
        $unresolved = $error->failed;
    }
}
```

Use international digits with an optional leading plus. A per-message sender takes
precedence over the configured Viber sender and general sender. Use [ViberOptions](src/ViberOptions.php)
for images, buttons and transaction flags. Empty optional Viber strings are omitted. The default local batch limit is 100,
configurable with `maxBatch`. Preflight every chunk with `validate()`.
Single calls use `sequence_id` with 1–40 letters, digits, dots, underscores or hyphens.
Use each value for one immutable request. A 507 replay must include the original recipient
and unambiguous result. [sendmulti](https://turbosms.ua/ua/api.html) uses stable
non-numeric keys and makes no deduplication guarantee. Access error 414 is a
lookup failure. Unzoned polling times remain unset.

## Callbacks

```php
$parser = new TurboSms\WebhookParser('example', $secret, $username, $password);
foreach ($parser->parse($body, $requestHeaders) as $receipt) {
    $outcome = $repository->apply($receipt);
}
```

Configure [JSON POST callbacks](https://turbosms.ua/en/callback.html) for DLR_SMS_API and
DLR_VIBER_API. Require HTTPS in the application and enforce HTTP Basic credentials.
Pass the raw body and header lists. The event signature covers the ID alone.
Reconcile suspicious payloads independently. Keep the actual reported channel on
hybrid routes. Store authenticated events before acknowledging and replay early
unmatched reports after recording the submission.
