# 部署指南

## 一、环境要求

### 必须安装

- **PHP 8.1 或以上版本但小于8.5**（推荐 8.2+）
- **SQLite**（PHP 自带，无需单独安装）

### 必须启用的 PHP 扩展

| 扩展 | 用途 | 说明 |
|------|------|------|
| `pdo_sqlite` | 数据库连接 | 必须 |
| `curl` | AI 接口调用 | 必须 |
| `mbstring` | 多字节字符串处理 | 必须 |
| `json` | JSON 处理 | 通常默认启用 |
| `openssl` | HTTPS 请求 | 通常默认启用 |

### 可选扩展（影响 Office 文件生成）

| 扩展 | 用途 | 不安装的后果 |
|------|------|-------------|
| `zip` | 压缩包处理 | Word/Excel/PPT 无法生成 |
| `xml` | XML 解析 | Word 文档无法生成 |
| `xmlwriter` | XML 写入 | Word 文档无法生成 |
| `dom` | DOM 操作 | Word 文档无法生成 |

> **提示**：Windows 下在 `php.ini` 中取消注释对应 `extension=xxx` 即可启用。

---

## 二、Composer 依赖（可选）

项目使用了 Composer 管理第三方库，主要是 **PHPWord / PHPSpreadSheet / PHPPresentation** 这三个 Office 文件生成库。

### 不安装 Composer 会怎样？

- 网站核心功能（概念探索、AI 对话、图谱、笔记、收藏等）**完全正常**
- 聊天中的 **Word / Excel / PPT 文件导出功能无法使用**

### 安装方法（可选）

```bash
composer install
```

> 如果不需要 Office 文件生成功能，可以跳过此步骤。

---

## 三、部署步骤

### 1. 解压项目

把压缩包解压到任意目录，例如：`D:\myproject\sxxk`

### 2. 配置 PHP

确保 `php.ini` 中启用了上述必须的扩展，验证方法：

```bash
php -m | findstr pdo_sqlite
php -m | findstr curl
php -m | findstr mbstring
```

### 3. 启动服务

```bash
php -S localhost:8000 -t public
```

### 4. 访问安装页面

浏览器打开：`http://localhost:8000/setup/`

安装向导会自动：
- 检查环境是否满足要求
- 引导你填写站点地址、AI 接口密钥等信息
- 自动生成 `.env` 配置文件
- 自动创建数据库
- 自动执行数据迁移
- 创建管理员账号

### 5. 安装完成后

**务必禁用安装向导**（安全考虑）：

删除public目录下的setup目录



---

## 四、生产环境建议

- 使用 **Nginx / OpenResty + PHP-FPM** 代替 PHP 内置服务器
- 站点根目录指向 `public/` 目录，**不要暴露整个项目**
- `.env` 中的 `APP_DEBUG` 设为 `false`
- `SSL_VERIFY` 设为 `true`

---

## 五、常见问题
### Q: 安装好拓展了但是安装向导提示拓展未安装之类的怎么办？

A: 检查权限，赋予全部文件0777权限，重启服务。安装完成后可降级权限。

### Q: 提示 "PDO SQLite 未安装" 怎么办？

A: 在 `php.ini` 中找到 `;extension=pdo_sqlite`，去掉前面的分号，重启 PHP。

### Q: 生成 Word 文档报错怎么办？

A: 检查是否安装了 `composer install`，以及是否启用了 `zip`、`xml`、`xmlwriter`、`dom` 扩展。

### Q: AI 接口调用失败？

A: 检查 `.env` 中的 `DEEPSEEK_API_KEY` 是否正确，以及 `curl` 扩展是否启用。


要想启动聊天功能，请在后台聊天模块进行进一步的配置
