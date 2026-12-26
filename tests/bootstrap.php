<?php
declare(strict_types=1);

$autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('找不到根项目 vendor/autoload.php：' . $autoload);
}

require $autoload;

$app = new \think\App();
$app->initialize();
