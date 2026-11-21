## 简介

<p align="center">
  <img src="https://user-images.githubusercontent.com/2666735/30165599-36623bea-93a6-11e7-8956-1ddf99ce0e6f.png" alt="Meting">
</p>

> 🍰 聚合音乐 API 框架，已接入网易云音乐、QQ 音乐、酷狗音乐和酷我音乐

### 主要特性

- **多平台支持** - 支持网易云音乐、QQ 音乐、酷狗音乐和酷我音乐四大主流音乐平台。
- **单文件集成** - 引入一个 PHP 文件即可使用，无需安装第三方软件包。
- **统一格式** - 不同平台的歌曲可转换为同一组字段。

## 运行要求

- PHP 5.4 或更高版本。
- 启用网络请求扩展（`curl`）和加密扩展（`openssl`）。
- 读取酷我专辑的格式化曲目列表时，还需启用文档解析扩展（`dom`）。

## 快速开始

### 基本用法

在网易云音乐搜索 Adele 的《Hello》，取第一页的十条结果。

```php
<?php
use Metowolf\Meting;

require __DIR__ . '/src/Meting.php';

$api = new Meting('netease');
$result = $api->format(true)->search('Hello Adele', ['page' => 1, 'limit' => 10]);

if ($api->error) {
    echo '搜索请求失败：', $api->status, PHP_EOL;
    return;
}

foreach (json_decode($result, true) as $song) {
    echo $song['name'], ' / ', implode('、', $song['artist']), PHP_EOL;
}
```

## 接口说明

### 创建客户端

`new Meting($server)` 接受平台标识字符串，默认使用网易云音乐（`netease`）。可用 `Meting::getSupportedPlatforms()` 获取标识列表，或用 `Meting::isSupported($server)` 检查某个标识。

### 支持的平台

勾选表示本客户端已实现相应方法。能否取得具体曲目的播放地址取决于平台响应及账号权限。

| 平台 | 标识 | 搜索 | 单曲 | 专辑 | 歌手 | 歌单 | 播放地址 | 歌词 | 封面 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 网易云音乐 | `netease` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| QQ 音乐 | `tencent` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| 酷狗音乐 | `kugou` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| 酷我音乐 | `kuwo` | ✅ | ✅ | ✅ | 受限 | 受限 | ✅ | ✅ | ✅ |

酷我可能拒绝默认客户端的歌手和歌单请求。此时 `format(true)` 会返回空列表，可查看 `$api->raw` 确认平台返回的原因。

### 数据格式

启用 `format(true)` 后，歌曲查询返回 JSON 字符串。下面是一条曲目记录的示例。歌手字段始终是数组，各类标识可能是数字或字符串，传给客户端时可直接使用原值。

```json
{
  "id": 35847388,
  "name": "Hello",
  "artist": ["Adele"],
  "album": "Hello",
  "pic_id": "1407374890649284",
  "url_id": 35847388,
  "lyric_id": 35847388,
  "source": "netease"
}
```

## 使用须知

- 请遵守音乐平台的服务条款和适用的著作权规定。
- 平台可能调整接口，部分功能也会因地区和账号权限而异。
- 连续请求受到限制时，请降低访问频率。

## 相关项目

- [metowolf/Meting](https://github.com/metowolf/Meting)
