# simps/memobird

咕咕机（Memobird）PHP SDK。支持账号绑定、图文纸条、打印状态查询、单色位图转换、网页和 HTML 打印，覆盖[官方 Web API v0.5](https://open.memobird.cn/upload/webapi.pdf) 的 6 个接口。

需要 PHP 8.1 或以上版本、cURL 和 iconv 扩展。运行时无需第三方 PHP 包。仅本地图片转换需要支持 PNG 和 JPEG 的 GD 扩展。

## 先离线试用

在仓库根目录执行下列命令。无需 Access Key 或设备编号，示例只输出编码后的打印内容。

```bash
composer install
php examples/print.php
php examples/print.php --image=./photo.png
```

示例使用 UTF-8 文本作为输入。第一条 PHP 命令的输出如下。

```text
离线预览，未发送请求。
T:xOO6w6Osub65vrv6o6EK
```

## 在项目中安装

仓库当前为私有，尚未发布到 Packagist。确认本机 Git 有该仓库的读取权限后，在已有的 Composer 项目中运行以下命令。

```bash
composer config repositories.memobird git https://github.com/simps/memobird.git
composer require simps/memobird:dev-main --prefer-source
```

## 绑定、打印、查状态

在[咕咕机开放平台](https://open.memobird.cn/user/index)申请开发者权限并取得 Access Key。按官方说明，双击设备按键可以打印设备编号。开发者自行指定一个稳定的用户标识，例如业务系统中的用户编号。

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Simps\Memobird\Client;
use Simps\Memobird\Exception\MemobirdException;

try {
    $client = new Client((string) getenv('MEMOBIRD_ACCESS_KEY'));
    $deviceId = (string) getenv('MEMOBIRD_DEVICE_ID');
    $userId = $client->bind($deviceId, (string) getenv('MEMOBIRD_USER_IDENTIFIER'));

    $job = $client->printPaper($deviceId, $userId, "你好，咕咕机！\n");
    printf("任务 %s，设备 %s\n", $job->printContentId, $job->deviceId);

    $status = $client->getPrintStatus($job->printContentId);
    echo $status->printed ? "已打印\n" : "尚未打印\n";
} catch (MemobirdException $e) {
    error_log($e->getMessage());
}
```

保存绑定得到的整数用户 ID，后续可直接传给打印方法。一个客户端可以操作多台设备，每次显式传入设备编号及对应的用户 ID。打印任务 ID 统一返回字符串，保留前导零和长编号。

仓库自带的 [CLI 示例](examples/print.php) 读取相同的三个环境变量。只有显式传入 `--send` 才会绑定设备并提交一张纸条。

```bash
php examples/print.php --send
```

## 图文混排

图片输入是 PNG 或 JPEG 的原始字节。按需选择一种转换方式。

```php
use Simps\Memobird\Bitmap;
use Simps\Memobird\Paper;

$bytes = file_get_contents(__DIR__ . '/photo.png');
if ($bytes === false) {
    throw new RuntimeException('无法读取图片');
}

// 本地转换。按比例缩小，保留小图原尺寸，透明区域使用白底。
$bitmap = Bitmap::fromImage($bytes, maxWidth: 384, threshold: 128);

// 如需改用官方转换，将上一行替换为下面这行。原图会上传到咕咕机平台。
// $bitmap = $client->convertImage($bytes);

$paper = (new Paper())
    ->text("今日照片\n")
    ->image($bitmap)
    ->text("\n拍摄于杭州");

$job = $client->printPaper($deviceId, $userId, $paper);
```

- 纯图片纸条可直接传入 `(new Paper())->image($bitmap)`。已有单色 BMP 的 Base64 数据可用 `Bitmap::fromBase64($base64)` 导入。
- 本地转换的默认最大宽度为 384 像素，可按设备纸宽调整。阈值范围为 0 到 255，值越大，黑色像素越多。为限制内存占用，本地转换最多接受 16,777,216 像素的源图。
- `Paper` 按调用顺序追加内容。每张新纸条应创建新的 `Paper`。`content()` 返回可直接提交的图文串。

## 打印网页或 HTML

```php
$job = $client->printUrl($deviceId, $userId, 'https://example.com/receipt/123');
```

也可以传入 UTF-8 的 HTML 源码。

```php
$html = '<html><body><h1 style="font-size:20px">取件单</h1><p>编号 123</p></body></html>';
$job = $client->printHtml($deviceId, $userId, $html);
```

网页应能由平台直接加载，优先使用静态或服务端渲染页面。图片使用完整 URL，CSS 写在 HTML 内。文本和 HTML 由 SDK 处理 GBK、Base64 和表单编码，无需预先转码。无法转换为 GBK 的字符（例如部分 emoji）会触发输入异常。

## 请求与错误处理

```php
$client = new Client(
    accessKey: (string) getenv('MEMOBIRD_ACCESS_KEY'),
    baseUrl: 'https://open.memobird.cn',
    connectTimeout: 3.0,
    timeout: 10.0,
);
```

以上为默认地址、连接超时和请求总超时，单位为秒。请求使用同步 POST，时间戳采用北京时间。只把地址改成可信服务，所有请求均包含密钥。SDK 不跟随重定向，也不会自动重发请求。

| 方法 | 返回值 | 官方路径 |
| --- | --- | --- |
| `bind($deviceId, $userIdentifier)` | `int` | `/home/setuserbind` |
| `printPaper($deviceId, $userId, $content)` | `Result\PrintResult` | `/home/printpaper` |
| `getPrintStatus($printContentId)` | `Result\PrintStatus` | `/home/getprintstatus` |
| `convertImage($bytes)` | `Bitmap` | `/home/getSignalBase64Pic` |
| `printUrl($deviceId, $userId, $url)` | `Result\PrintResult` | `/home/printpaperFromUrl` |
| `printHtml($deviceId, $userId, $html)` | `Result\PrintResult` | `/home/printpaperFromHtml` |

打印和查询结果都包含 `printContentId` 和 `printed`。平台调用成功时，只有打印返回的 `result` 或查询返回的 `printflag` 为 1 才表示已打印。若 `printed` 为 `false`，稍后用同一任务 ID 再查。**打印请求超时后设备仍有可能收到内容，请先核对任务或设备，避免重复打印。**

所有 SDK 异常都位于 `Simps\Memobird\Exception`，继承 `MemobirdException`。

| 异常 | 处理建议 |
| --- | --- |
| `InvalidInputException` | 检查空值、用户 ID、URL、字符编码和图片格式 |
| `MissingExtensionException` | 安装所需扩展，缺少 GD 时可选用官方转换 |
| `TransportException` | 检查网络和超时配置。`getCode()` 返回 cURL 错误码，`httpStatus` 记录非 2xx 响应的状态码 |
| `ApiException` | 通过 `getCode()` 和 `getMessage()` 检查平台错误，例如授权失败或限流 |
| `InvalidResponseException` | 检查平台返回的 JSON、必需字段或单色位图是否有效 |

## 开发与测试

```bash
composer validate --strict
composer check
```

`composer check` 依次运行 PHPUnit、PHPStan 最高等级检查和 PHP-CS-Fixer 代码风格检查。可分别运行 `composer test`、`composer analyse` 和 `composer cs-check`。HTTP 测试需要允许 `proc_open` 和本机回环端口，启动临时 PHP 服务验证真实 cURL 表单。测试使用模拟响应，不访问打印平台，不需要真实凭据。

## 许可证

[Apache-2.0](LICENSE)
