# Choosing queue properties

A worker pool often needs a named queue that outlives individual workers.
A subscriber interested only in new events can use a private queue per connection.

```php
$channel->queue_declare('jobs', false, true, false, false);
list($inbox) = $channel->queue_declare('', false, false, true, true);
```

The first declaration can be shared by the producer and workers. Keep their
properties equivalent. RabbitMQ can close the channel with `PRECONDITION_FAILED`
if an existing queue has incompatible settings. In the second declaration,
use the returned `$inbox` name for binding and consuming.

| Argument in order | Library default | Effect |
| --- | --- | --- |
| `queue` | `''` | Ask the broker to generate a name, or pass a fixed name. |
| `passive` | `false` | Set to true to check for an existing queue. A missing queue closes the channel. Use a disposable channel for a probe. |
| `durable` | `false` | A durable queue survives broker restarts. Publish persistent messages for data that must survive too. |
| `exclusive` | `false` | Restrict access to the declaring connection. RabbitMQ removes the queue when that connection goes away. |
| `auto_delete` | `true` | After at least one consumer has subscribed, remove the queue when the last consumer goes away. Polling with `basic_get` alone does not trigger this. |
| `nowait` | `false` | If true, skip the declaration reply. There is no generated name or count to read. |
| `arguments` | empty array | Optional settings such as a message TTL, commonly supplied as an `AMQPTable`. |
| `ticket` | `null` | Leave this protocol parameter at its default. |

The default flags describe the PHP method. Choose flags explicitly for your broker
and queue type. For instance, a temporary exclusive queue avoids relying on support
for non-durable, non-exclusive queues.

## Exclusive queue or exclusive consumer?

The fourth argument to `queue_declare` restricts the **connection**. The fifth
argument to `basic_consume` requests a single **consumer** on a queue that
supports exclusive consumers. The [exclusive demo](../demo/amqp_consumer_exclusive.php)
sets both. Two processes running it with an empty queue name get different
queues. Give them the same fixed name in an isolated test to see the second
connection fail at declaration, before it can even subscribe.
