<?php

require_once 'vendor/autoload.php';

use App\Bot;

function dd($data)
{
    var_dump($data);die;
}

// === Запуск ===
$bot = new Bot();

while (true) {
    $bot->run();
    $interval = $bot->config['check_interval_minutes'] ?? 60;
    sleep($interval * 60);
}