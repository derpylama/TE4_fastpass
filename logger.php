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