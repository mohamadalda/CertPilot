<?php

// Rahasia dibaca dari file (Docker secret) bila ada, sehingga tidak ikut di database maupun env.
$secret = function (string $name) {
    $file = env($name.'_FILE');

    return $file && is_readable($file) ? trim(file_get_contents($file)) : env($name);
};

return [
    'master_key' => $secret('MASTER_KEY'),
    'executor_url' => env('EXECUTOR_URL', 'http://executor:8000'),
    'executor_token' => $secret('EXECUTOR_TOKEN'),
    'reminder_days' => [30, 14, 7],

    // Nilai awal; bisa diubah admin di halaman Pengaturan.
    'defaults' => [
        'commit_timeout' => 120,
        'backup_retention_days' => 30,
        'ai_enabled' => true,
        'ai_driver' => 'ollama',
        'ollama_url' => env('OLLAMA_URL', 'http://ollama:11434'),
        'ollama_model' => env('OLLAMA_MODEL', 'qwen2.5:7b'),
        'anthropic_model' => 'claude-sonnet-5-6',
        'anthropic_key' => null,
        'notify_emails' => '',
        'telegram_token' => null,
        'telegram_chat_id' => '',
    ],
    'sealed_settings' => ['anthropic_key', 'telegram_token'],
];
