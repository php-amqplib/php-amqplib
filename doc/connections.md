# Identifying a connection and configuring heartbeats

To find a worker in RabbitMQ's management UI, supply a descriptive connection
name before opening the connection. The name is visible to operators. Keep
credentials and message data out of it.

After loading [the demo configuration](../demo/config.php), this example
uses the stream transport and the demo's host, port and credentials.

```php
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;

$config = new AMQPConnectionConfig();
$config->setHost(HOST);
$config->setPort((int) PORT);
$config->setUser(USER);
$config->setPassword(PASS);
$config->setVhost(VHOST);
$config->setConnectionName('orders-worker');
$config->setHeartbeat(15);
$config->setReadTimeout(35);
$config->setWriteTimeout(35);

$connection = AMQPConnectionFactory::create($config);
try {
    echo 'Negotiated heartbeat in seconds: ', $connection->getHeartbeat(), PHP_EOL;
} finally {
    $connection->close();
}
```

The factory uses the smaller of the read and write timeouts for a stream.
Here both are longer than twice the requested heartbeat. Check the negotiated
value on the connection and the `connection_name` client property on the broker.

## When the callback takes longer than the heartbeat

While waiting for deliveries, `AMQPChannel::consume()` periodically services
the connection. A long blocking callback can stop that loop from running.
On a CLI process with PCNTL, the [heartbeat sender](../demo/amqp_consumer_pcntl_heartbeat.php)
can help during long tasks. It uses `SIGALRM` and enables asynchronous signals.
Avoid installing another alarm handler in the same process. Unregister the
sender before closing the connection and create a new sender after reconnecting.

Heartbeats help detect a lost connection. The application still needs to
[recover its channels and subscriptions](../demo/connection_recovery_consume.php).
