<?php

if ($argc < 2) {
    echo "Usage: php log_worker.php <log_file_path>" . PHP_EOL;
    exit(1);
}

$data = json_decode(base64_decode($argv[1]), true);

if (!$data) {
    exit;
}

sleep(2); // Simulate some delay in processing

$logFile = __DIR__ . DIRECTORY_SEPARATOR . 'order.log';

$line = sprintf(
    "[%s] [%s] %s %s%s",
    date('Y-m-d H:i:s'),
    $data['level'],
    $data['message'],
    json_encode($data['context']),
    PHP_EOL
);

file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);