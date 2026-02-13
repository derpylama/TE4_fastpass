<?php

class Logger
{
    private string $filePath;    
    private string $workerPath;

    public function __construct(string $workerPath, string $filePath = __DIR__ . '/order.log')
    {
        $this->filePath = $filePath;
        $this->workerPath = $workerPath;
    }

    public function log(string $level, string $message, array $context = []): void
    {
        try {
            $this->write($level, $message, $context);
        } catch (\Throwable $e) {   
            // Logging must NEVER break the app
        }
    }

    private function write(string $level, string $message, array $context): void
    {
        $fp = fopen($this->filePath, 'a');

        if ($fp === false) {
            return;
        }

        try {
            if (flock($fp, LOCK_EX)) {

                $timestamp = date('Y-m-d H:i:s');

                $contextString = '';
                if (!empty($context)) {
                    $contextString = ' ' . json_encode($context);
                }

                $line = "[{$timestamp}] [{$level}] {$message}{$contextString}" . PHP_EOL;

                fwrite($fp, $line);
                fflush($fp);

                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    public function logAsync(string $level, string $message, array $context = []): void
    {
        $payload = base64_encode(json_encode([
            'level' => $level,
            'message' => $message,
            'context' => $context
        ]));
    
        // $phpPath = escapeshellarg(PHP_BINARY);
        $phpPath = escapeshellarg("C:\\xampp\\php\\php.exe"); // Adjust this path as needed
        $workerPath = escapeshellarg($this->workerPath);
        $payloadArg = escapeshellarg($payload);
    
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows
            $command = "start /B /min \"\" $phpPath $workerPath $payloadArg";

            // echo $command;
            // die();

        }
    
        // exec($command);
        pclose(popen($command, 'r'));
    }
}