# Memobird PHP SDK

咕咕机（Memobird）的 PHP SDK，支持设备绑定、文字与图片打印、图文混排、网页与 HTML 打印，以及打印状态查询。默认使用原生 cURL，也可以复用项目中的 PSR-18 客户端。

[Packagist](https://packagist.org/packages/simps/memobird) · [咕咕机开放平台](https://open.memobird.cn/user/index) · [官方 API 文档](https://open.memobird.cn/upload/webapi.pdf)

## 安装

```bash
composer require simps/memobird
```

需要 PHP 8.1 及以上版本和 `ext-iconv`。默认客户端需要 `ext-curl`，无需额外安装 PHP 包。本地转换图片需要 `ext-gd`，文字转图片还需要 GD 支持 FreeType。

## 打印第一张纸条

1. 在[咕咕机开放平台](https://open.memobird.cn/user/index)申请开发者权限，获取 Access Key，写入环境变量 `MEMOBIRD_ACCESS_KEY`。
2. 双击咕咕机按键，设备会打印出设备编号。将编号写入环境变量 `MEMOBIRD_DEVICE_ID`。
3. 为用户选一个固定标识，例如业务系统中的用户编号 `user-1001`。个人使用时也可以用自己的昵称。

```php
<?php

declare(strict_types=1);

use Simps\Memobird\Client;

require __DIR__ . '/vendor/autoload.php';

$accessKey = (string) getenv('MEMOBIRD_ACCESS_KEY');
$deviceId = (string) getenv('MEMOBIRD_DEVICE_ID');
$client = new Client($accessKey);

$userId = $client->bind($deviceId, 'user-1001');
$job = $client->printPaper($deviceId, $userId, "你好，咕咕机！\n");

printf("打印任务 %s，%s\n", $job->printContentId, $job->printed ? '已打印' : '尚未打印');
```

`user-1001` 是你指定的用户标识，`$userId` 是平台在绑定后返回的整数 ID。**保存 `$deviceId` 和 `$userId`，后续打印时直接复用。** 一个 `Client` 可以操作多台设备，打印时传入对应的设备编号和用户 ID 即可。

### 查询打印状态

`printPaper()`、`printUrl()` 和 `printHtml()` 都返回 `PrintResult`，包含设备编号 `deviceId`、任务编号 `printContentId` 和打印状态 `printed`。请按字符串保存任务编号，以保留前导零和长编号。

如果 `printed` 为 `false`，稍后用原任务编号查询进度。

```php
$status = $client->getPrintStatus($job->printContentId);
echo $status->printed ? "已打印\n" : "尚未打印\n";
```

> 打印请求超时后，设备仍可能收到纸条。请先核对任务状态或设备出纸情况，避免重复打印。

## 文字转图片

如果打印文字时只出白纸，或需要指定字体，可以在创建客户端时传入本地字体路径。`printPaper()` 的调用方式不变。

```php
$client = new Client($accessKey, font: __DIR__ . '/fonts/NotoSansSC-Regular.ttf');
$job = $client->printPaper($deviceId, $userId, "你好，咕咕机！\nWelcome to Memobird");
```

请自行准备包含所需字符的 TTF 或 OTF 字体。SDK 在本地将文字绘制成单色位图，只上传打印内容，不上传字体文件。未设置 `font` 时，SDK 仍发送原生文字，无需 GD。

要调整排版，传入 `TextRenderer`。下例列出了各参数的默认值。

```php
use Simps\Memobird\TextRenderer;

$renderer = new TextRenderer(
    fontPath: __DIR__ . '/fonts/NotoSansSC-Regular.ttf',
    fontSize: 18,       // 磅
    width: 384,         // 设备可打印宽度，单位为像素
    lineSpacing: 6,     // 行间距，单位为像素
    marginLeft: 8,      // 左边距，单位为像素
    marginRight: 8,     // 右边距，单位为像素
    align: 'left',      // left、center 或 right
);
$client = new Client($accessKey, font: $renderer);
```

文字按可用宽度自动换行，保留手动换行和空行，英文优先在单词之间换行。单段文字生成的位图最多支持 16,777,216 像素。空白文本、无效字体或超出限制的内容会在发送前抛出异常。

图文混排时，`font` 只作用于 `Paper::text()`，原有图片和排列顺序保持不变。`printUrl()` 和 `printHtml()` 不受影响。

## 图片与图文混排

`Paper` 按调用顺序排列文字和图片。每张纸条创建一个新的 `Paper`，只调用 `image()` 就能打印纯图片。

```php
use Simps\Memobird\Bitmap;
use Simps\Memobird\Paper;

$bytes = file_get_contents(__DIR__ . '/photo.png');
if ($bytes === false) {
    throw new RuntimeException('无法读取图片');
}

$bitmap = Bitmap::fromImage($bytes, maxWidth: 384, threshold: 128);

$paper = (new Paper())
    ->text("今日照片\n")
    ->image($bitmap)
    ->text("\n拍摄于杭州");

$job = $client->printPaper($deviceId, $userId, $paper);
```

根据图片来源，选择一种方式生成 `Bitmap`。

| 方式 | 调用 | 说明 |
| --- | --- | --- |
| 本地转换 | `Bitmap::fromImage($bytes)` | 用 GD 处理 PNG 或 JPEG，透明区域填充白色 |
| 平台转换 | `$client->convertImage($bytes)` | 将 PNG 或 JPEG 原图上传至咕咕机平台，无需 GD |
| 导入单色位图 | `Bitmap::fromBase64($base64)` | 直接使用已编码为 Base64 的 1 位 BMP |

本地转换时，`maxWidth` 默认为 384 像素，超宽图片会等比缩小。`threshold` 默认为 128，可设置为 0～255，数值越大，黑色区域越多。源图最多支持 16,777,216 像素。

## 打印网页或 HTML

`printUrl()` 接收咕咕机平台可以直接访问的完整 URL。优先选择静态页面或服务端渲染的页面。

```php
$job = $client->printUrl($deviceId, $userId, 'https://example.com/receipt/123');
```

`printHtml()` 接收 UTF-8 编码的 HTML 源码。将 CSS 写在页面内，图片使用完整 URL。

```php
$html = '<html><body><h1 style="font-size:20px">取件单</h1><p>编号 123</p></body></html>';
$job = $client->printHtml($deviceId, $userId, $html);
```

SDK 会自动对原生文字和 HTML 进行 GBK、Base64 和表单编码。遇到 GBK 无法表示的字符时，SDK 会抛出 `InvalidInputException`。`Paper::text()` 保留 UTF-8 原文，到 `content()` 或 `printPaper()` 生成原生文字时才检查 GBK 编码。文字转图片时无需 GBK 转码。

## HTTP 客户端

### 原生 cURL

`new Client($accessKey)` 使用以下默认配置。超时单位为秒，SDK 不会自动重试或跟随重定向。请求中包含密钥，仅将 `baseUrl` 设置为可信地址。

```php
$client = new Client(
    accessKey: $accessKey,
    baseUrl: 'https://open.memobird.cn',
    connectTimeout: 3.0,
    timeout: 10.0,
);
```

### PSR-18

通过 `httpClient` 传入已有的 [PSR-18](https://www.php-fig.org/psr/psr-18/) 客户端即可复用连接配置。此时请在传入的客户端上设置超时，并关闭自动重试和重定向。SDK 的 `connectTimeout` 和 `timeout` 仅用于默认 cURL 客户端。

**Guzzle 7**

```bash
composer require guzzlehttp/guzzle:^7.8
```

```php
$http = new \GuzzleHttp\Client(['connect_timeout' => 3.0, 'timeout' => 10.0]);
$client = new Client($accessKey, httpClient: $http);
```

**Symfony HttpClient**

```bash
composer require symfony/http-client psr/http-client nyholm/psr7
```

```php
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

$http = HttpClient::create(['max_duration' => 10.0, 'max_redirects' => 0]);
$client = new Client($accessKey, httpClient: new Psr18Client($http));
```

### 自定义请求工厂

SDK 优先使用客户端提供的 [PSR-17](https://www.php-fig.org/psr/psr-17/) 请求工厂，其次查找已安装的 Guzzle 或 Nyholm 工厂。也可以显式传入请求工厂和流工厂。若同一个工厂实现了两种接口，可省略第三个参数。

```php
use Simps\Memobird\Http\Psr18Transport;

$transport = new Psr18Transport($psr18Client, $requestFactory, $streamFactory);
$client = new Client($accessKey, httpClient: $transport);
```

自定义传输可实现 `Simps\Memobird\Http\TransportInterface`。`post($url, $form)` 接收完整地址和已编码的表单，返回 `[$httpStatus, $responseBody]`。请勿在日志中记录含密钥的表单原文。

## 异常处理

SDK 异常均位于 `Simps\Memobird\Exception` 命名空间，可统一捕获 `MemobirdException`，也可按异常类型分别处理。

| 异常 | 处理方式 |
| --- | --- |
| `InvalidInputException` | 检查必填参数、用户 ID、URL、字符编码、图片格式、字体路径和排版参数 |
| `MissingExtensionException` | 文字转图片需要支持 FreeType 的 GD。仅转换 PNG 或 JPEG 时也可使用平台转换 |
| `TransportException` | 查看 `httpStatus` 获取非 2xx 状态码。原生 cURL 网络错误可通过 `getCode()` 获取错误码 |
| `ApiException` | 通过 `getCode()` 和 `getMessage()` 排查授权失败、访问限流等平台错误 |
| `InvalidResponseException` | 检查平台返回的 JSON、必需字段或单色位图是否有效 |

## 许可证

[Apache-2.0](LICENSE)
