# TurboSMS Integration
[![Test & Lint](https://github.com/wearesho-team/turbosms-message-delivery/actions/workflows/php.yml/badge.svg?branch=master)](https://github.com/wearesho-team/turbosms-message-delivery/actions/workflows/php.yml)
[![Latest Stable Version](https://poser.pugx.org/wearesho-team/turbosms-message-delivery/v/stable.png)](https://packagist.org/packages/wearesho-team/turbosms-message-delivery)
[![Total Downloads](https://poser.pugx.org/wearesho-team/turbosms-message-delivery/downloads.png)](https://packagist.org/packages/wearesho-team/turbosms-message-delivery)
[![codecov](https://codecov.io/gh/wearesho-team/turbosms-message-delivery/branch/master/graph/badge.svg)](https://codecov.io/gh/wearesho-team/turbosms-message-delivery)

[wearesho-team/message-delivery](https://github.com/wearesho-team/message-delivery) implementation of
[Delivery\ServiceInterface](https://github.com/wearesho-team/message-delivery/blob/master/src/ServiceInterface.php)

For ordinary SMS inject `Wearesho\Delivery\SenderInterface`. See [the configuration example](UPGRADE.md#ordinary-sms).

Compatibility: tested on PHP 8.4, PHP 8.5

## Usage

See the [5.0 migration guide](UPGRADE.md) for scoped submission, lookup and callbacks.

| Variable              | Required | Description                                    |
|-----------------------|----------|------------------------------------------------|
| TURBOSMS_HTTP_TOKEN   | Yes      | HTTP API Token                                 |
| TURBOSMS_SENDER       | no       | Sender name, that was declared in your account |
| TURBOSMS_VIBER_SENDER | no       | Viber-specific sender name (optional)          |

## Authors
- [Roman <KartaviK> Varkuta](mailto:roman.varkuta@gmail.com)
- [Oleksander Letnikov](mailto:reclamme@gmail.com)

## License
[MIT](./LICENSE)
