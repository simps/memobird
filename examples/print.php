<?php

declare(strict_types=1);

use Simps\Memobird\Bitmap;
use Simps\Memobird\Client;
use Simps\Memobird\Exception\MemobirdException;
use Simps\Memobird\Paper;
use Simps\Memobird\TextRenderer;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['send', 'image:', 'font:']);
try {
    $font = $options['font'] ?? null;
    if ($font !== null && !is_string($font)) {
        throw new RuntimeException('请用 --font=文件路径 指定一个本地字体文件。');
    }
    $renderer = $font === null ? null : new TextRenderer($font);
    $paper = (new Paper())->text("你好，咕咕机！\n");
    if (isset($options['image'])) {
        $path = $options['image'];
        if (!is_string($path) || !is_file($path) || ($bytes = @file_get_contents($path)) === false) {
            throw new RuntimeException('请用 --image=文件路径 指定可读的 PNG 或 JPEG 文件。');
        }
        $paper->image(Bitmap::fromImage($bytes));
    }

    if (!isset($options['send'])) {
        echo "离线预览，未发送请求。\n", $paper->content($renderer), "\n";
        exit(0);
    }

    $ak = getenv('MEMOBIRD_ACCESS_KEY');
    $deviceId = getenv('MEMOBIRD_DEVICE_ID');
    $identifier = getenv('MEMOBIRD_USER_IDENTIFIER');
    if ($ak === false || $deviceId === false || $identifier === false) {
        throw new RuntimeException('请先设置 MEMOBIRD_ACCESS_KEY、MEMOBIRD_DEVICE_ID 和 MEMOBIRD_USER_IDENTIFIER。');
    }

    $client = new Client($ak, font: $renderer);
    $userId = $client->bind($deviceId, $identifier);
    $job = $client->printPaper($deviceId, $userId, $paper);
    printf("用户 ID 为 %d，打印任务 ID 为 %s。\n", $userId, $job->printContentId);

    $status = $client->getPrintStatus($job->printContentId);
    echo $status->printed ? "已打印。\n" : "尚未打印，请稍后用任务 ID 查询状态。\n";
} catch (MemobirdException $e) {
    fwrite(STDERR, get_class($e) . ' ' . $e->getMessage() . "\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
