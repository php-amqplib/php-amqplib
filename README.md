# php-amqplib

[![PHPUnit tests](https://github.com/php-amqplib/php-amqplib/workflows/PHPUnit%20tests/badge.svg)](https://github.com/php-amqplib/php-amqplib/actions)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/php-amqplib/php-amqplib.svg?style=flat-square)](https://packagist.org/packages/php-amqplib/php-amqplib)
[![Total Downloads](https://img.shields.io/packagist/dt/php-amqplib/php-amqplib.svg?style=flat-square)](https://packagist.org/packages/php-amqplib/php-amqplib)
[![Software License](https://img.shields.io/badge/license-LGPL_2.1-brightgreen.svg?style=flat-square)](LICENSE)
[![codecov](https://codecov.io/gh/php-amqplib/php-amqplib/branch/master/graph/badge.svg?token=tgeYkUsaDM)](https://codecov.io/gh/php-amqplib/php-amqplib)

**`php-amqplib`** is a pure PHP implementation of the [AMQP 0-9-1 protocol](http://www.rabbitmq.com/tutorials/amqp-concepts.html). It is primarily tested against [RabbitMQ](http://www.rabbitmq.com/).

This library was originally used for the PHP examples in [RabbitMQ in Action](http://manning.com/videla/) and the [official RabbitMQ tutorials](http://www.rabbitmq.com/tutorials/tutorial-one-php.html).

## Table of Contents

- [Features](#features)
- [Project Status & Maintainers](#project-status--maintainers)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [Advanced Usage](#advanced-usage)
    - [Batch Publishing](#batch-publishing)
    - [Optimized Message Publishing](#optimized-message-publishing)
    - [Truncating Large Messages](#truncating-large-messages)
    - [Connection Recovery](#connection-recovery)
    - [Unix Signals](#unix-signals)
    - [Signal-based Heartbeat](#signal-based-heartbeat)
    - [Incoming Heartbeat Check](#incoming-heartbeat-check)
- [Debugging](#debugging)
- [Contributing](#tests-and-contributing)

## Features

- **Pure PHP:** No C extensions required.
- **AMQP 0-9-1 Support:** Compatible with RabbitMQ 3.x and later.
- **RabbitMQ Extensions:**
    - Exchange to Exchange Bindings
    - Basic Nack
    - Publisher Confirms
    - Consumer Cancel Notify
- **Connection Pooling:** Compatible with [AMQProxy](https://github.com/cloudamqp/amqproxy) for lower connection churn.
- **Interop:** Compatible with [enqueue/amqp-lib](https://github.com/php-enqueue/amqp-lib) for AMQP interop.

## Project Status & Maintainers

The project is currently maintained by [Ramūnas Dronga](https://github.com/ramunasd), [Luke Bakken](https://github.com/lukebakken), and several VMware engineers.

We welcome contributions! Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details.

> **Note:** This project is released with a [Contributor Code of Conduct](.github/CODE_OF_CONDUCT.md). By participating in this project you agree to abide by its terms.

## Requirements

- **PHP 8.0 or higher**
- [RabbitMQ 3.0 or later](http://www.rabbitmq.com/download.html)

## Installation

Ensure you have [Composer](http://getcomposer.org) installed, then run:

```bash
composer require php-amqplib/php-amqplib
```

This fetches the library into your `vendor` folder. You can then include the autoloader in your PHP files:

```php
require_once __DIR__.'/vendor/autoload.php';
```

Import the necessary classes:

```php
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
```

Upgrading an existing installation? See the [upgrade notes](UPGRADING.md).

## Quick Start

To try the library, open two terminals and start a consumer and publisher.

**Terminal 1 (Consumer):**
```bash
cd demo
php amqp_consumer.php
```

**Terminal 2 (Publisher):**
```bash
cd demo
php amqp_publisher.php "some text to publish"
```

You should see the message arrive in the first terminal. To stop the consumer, send a `quit` message:

```bash
php amqp_publisher.php quit
```

For a non-blocking consumer example, see `demo/amqp_consumer_non_blocking.php`.

## Advanced Usage

### Batch Publishing

If you are publishing many messages to the same exchange/routing key, you can use `batch_basic_publish` to improve performance.

```php
$ch = $connection->channel();

// Queue messages
$msg = new AMQPMessage('body 1');
$ch->batch_basic_publish($msg, $exchange);

$msg2 = new AMQPMessage('body 2');
$ch->batch_basic_publish($msg2, $exchange);

// Send all queued messages at once
$ch->publish_batch();
```

You can decide when to flush the batch (e.g., every 50 messages or 100) based on your throughput requirements.

### Optimized Message Publishing

If you are publishing many messages with identical properties (e.g., content type, delivery mode), reuse the `AMQPMessage` instance and update only the body. This avoids re-encoding the properties header for every message.

```php
$properties = [
    'content_type' => 'text/plain',
    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
];

// Create the message once
$msg = new AMQPMessage('', $properties);

// Loop and update only the body
foreach ($data as $body) {
    $msg->setBody($body);
    $ch->basic_publish($msg, $exchange);
}
```

### Truncating Large Messages

AMQP does not limit message size, but PHP's `memory_limit` might be hit if a very large message is received before the consumer callback is called.

You can set a body size limit on the channel:

```php
$channel->setBodySizeLimit(1024 * 1024); // 1MB limit
```

- Messages exceeding this limit are truncated.
- The message object will have `$is_truncated` set to `true` and `$body_size` reflecting the original size.
- To disable truncation, call `setBodySizeLimit(0)`.

### Connection Recovery

Since `php-amqplib` is single-threaded, you should implement connection recovery in your application logic using exception handling.

Common connection exceptions include:
- `PhpAmqpLib\Exception\AMQPConnectionClosedException`
- `PhpAmqpLib\Exception\AMQPIOException`
- `\RuntimeException`
- `\ErrorException`

**Example Recovery Loop:**

```php
$connection = null;
$channel = null;

while (true) {
    try {
        if (!$connection) {
            $connection = new AMQPStreamConnection('localhost', 5672, 'guest', 'guest');
            $channel = $connection->channel();
        }
        
        // Subscribe to single queue
        $channel->basic_consume('my_queue', '', false, false, false, false, $callback);
        // Wait and process all incoming messages in an endless loop until connection exception or manual stop using self::stopConsume()
        $channel->consume();       
    } catch (\PhpAmqpLib\Exception\AMQPException $e) {
        // Log and clean up
        if ($channel) {
            $channel->close();
        }
        if ($connection) {
            $connection->close();
        }
        $connection = null;
        $channel = null;
        
        // Wait before retrying
        sleep(1);
        
    } catch (\Exception $e) {
        // Handle application errors differently
        // ...
    }
}
```

See `demo/connection_recovery_consume.php` for a full example.

### Unix Signals

If the [PCNTL extension](http://www.php.net/manual/en/book.pcntl.php) is installed (common on Linux), signals are dispatched between consumer loops. You can register custom handlers:

```php
$pcntlHandler = function ($signal) {
    switch ($signal) {
        case \SIGTERM:
        case \SIGINT:
            // Cleanup and exit
            exit(0);
        case \SIGHUP:
            // Restart logic
            break;
    }
};

pcntl_signal(\SIGTERM, $pcntlHandler);
pcntl_signal(\SIGINT,  $pcntlHandler);
```

To disable signal handling, define the constant before loading the library:
```php
define('AMQP_WITHOUT_SIGNALS', true);
```

### Signal-based Heartbeat

If using PCNTL (Linux), you can register a heartbeat sender to keep connections alive:

```php
use PhpAmqpLib\Connection\Heartbeat\PCNTLHeartbeatSender;

$sender = new PCNTLHeartbeatSender($connection);
$sender->register();
try {
    // ... your code ...
} finally {
    $sender->unregister();
}
```

### Incoming Heartbeat Check

The default heartbeat check counts both reads and writes as activity. A connection that keeps sending can therefore
stay open after incoming traffic stops. To check for incoming data as well, enable the option:

```php
<?php

use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;

$config = new AMQPConnectionConfig();
$config->setHeartbeat(30);
$config->enableIncomingHeartbeatCheck(true);
$connection = AMQPConnectionFactory::create($config);

```

Unread data also keeps the connection open, so a client that only publishes is not disconnected just because it
never reads. Those bytes may be old: this check cannot establish that the peer is still reachable while they remain
unread. A publish-only application must periodically read incoming frames to detect a later loss of incoming traffic.

Leave the option off behind a proxy that sends heartbeats only to a client that sends nothing, such as AMQProxy
before 3.2.1.

## Debugging

To enable protocol-level debugging, define this constant before running your script:

```php
define('AMQP_DEBUG', true);
```

## API Documentation

[http://php-amqplib.github.io/php-amqplib/](http://php-amqplib.github.io/php-amqplib/)

## Tutorials

- [Official RabbitMQ Tutorials](http://www.rabbitmq.com/tutorials/tutorial-one-php.html)
- [Choose an exchange and route messages](doc/routing.md)
- [Declare shared and exclusive queues](doc/queues.md)
- [Acknowledge deliveries and stop consumers](doc/consumers.md)
- [Handle publisher confirms and mandatory returns](doc/confirms.md)
- [Expire and dead-letter messages](doc/dead-lettering.md)
- [Name connections and configure heartbeats](doc/connections.md)
- [Poll for messages with `basic_get`](demo/basic_get.php)

## Contributing

Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details on how to run tests and submit changes.

## License

This project is licensed under the LGPL 2.1. See [LICENSE](LICENSE) for more information.
