# Upgrade notes

## From 3.5.x to 3.6.0

### AMQPSSLConnection constructor

In 3.6.0, `AMQPSSLConnection` no longer accepts the `$ssl_protocol`
constructor argument.

- Remove the old eighth argument if you used it to pass a protocol string.
  Passing that string in position eight now throws a `TypeError`.
- If you passed an `AMQPConnectionConfig` as the ninth positional argument,
  pass it in position eight instead.
- Calls using only the first seven positional arguments do not need a
  signature change.

See the constructor signatures in
[v3.5.4](https://github.com/php-amqplib/php-amqplib/blob/v3.5.4/PhpAmqpLib/Connection/AMQPSSLConnection.php)
and
[v3.6.0](https://github.com/php-amqplib/php-amqplib/blob/v3.6.0/PhpAmqpLib/Connection/AMQPSSLConnection.php).
