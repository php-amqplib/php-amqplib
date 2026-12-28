<?php

// Start this first: php amqp_message_headers_recv.php foo=bar
require __DIR__ . '/config.php';

use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

$headers = array_slice($argv, 1);
$usage = "Usage: $argv[0] header1=value1 [header2=value2]\n";
if (empty($headers)) {
    file_put_contents('php://stderr', $usage);
    exit(1);
}

$bindArguments = [];
foreach ($headers as $header) {
    $parts = explode('=', $header, 2);
    if (count($parts) !== 2 || $parts[0] === '') {
        file_put_contents('php://stderr', $usage);
        exit(1);
    }
    $bindArguments[$parts[0]] = $parts[1];
}
$binding = new AMQPTable($bindArguments);

$connection = new AMQPStreamConnection(HOST, PORT, USER, PASS, VHOST);
$channel = $connection->channel();

$exchangeName = 'topic_headers_test';
$channel->exchange_declare($exchangeName, AMQPExchangeType::HEADERS);

list($queueName, ,) = $channel->queue_declare('', false, false, true);

$channel->queue_bind($queueName, $exchangeName, '', false, $binding);

echo ' [*] Waiting for logs. To exit press CTRL+C', "\n";

$callback = function (AMQPMessage $message) {
    echo PHP_EOL . ' [x] ', $message->getRoutingKey(), ':', $message->getBody(), "\n";
    echo 'Message headers follows' . PHP_EOL;
    var_dump($message->get('application_headers')->getNativeData());
    echo PHP_EOL;
};

$channel->basic_consume($queueName, '', false, true, true, false, $callback);
while ($channel->is_consuming()) {
    try {
        $channel->wait(null, false, 2);
    } catch (AMQPTimeoutException $exception) {
    }
    echo '*' . PHP_EOL;
}

$channel->close();
$connection->close();
