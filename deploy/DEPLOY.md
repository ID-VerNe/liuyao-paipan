# 六爻 AI 解卦 Agent · 虚拟主机部署说明

这套版本的运行形态是 **浏览器 Agent + 无状态 PHP 工具层**：

- 浏览器里跑 `AgentLoop`：一个 `messages`、一个 `while` 循环，模型按需调用工具；
- PHP 只负责排盘、事实层、规则/参考书查询、audit，以及转发 LLM 请求；
- API Key 只在服务端配置文件中，浏览器永远不接触；
- 不再需要 Cloudflare Worker，也不再依赖跨域 CORS。

## 1. 环境要求

- PHP **8.1+**（代码使用 `match`、typed properties、`str_starts_with`）
- 扩展：`curl`、`mbstring`、`openssl`、`json`；`pdo_sqlite` **建议装**——有它时配额计数存在一个 SQLite 库里（`$LIUYAO_SEC_DIR/quota/quota.sqlite`），没有就自动回退到"一个键一个 JSON 文件"，功能完全一样，只是并发抖动更大（见 `SECURITY-CHECKLIST.md` D 段第 13 条）
- Apache + `.htaccess`（`mod_rewrite` 推荐）；如果站点是纯 Nginx，需要把 `.htaccess` 的规则改写到 Nginx 配置
- 可写目录（会话、配额、密钥文件），位置由 `LIUYAO_SEC_DIR` 指定，**必须在 Web 根之外**（默认 `sys_get_temp_dir()/liuyao-sec`；指向 Web 根内会直接报错）。**线上必须显式设置**：共享主机的 `/tmp` 是同机多账户共享的，目录会以 `0700`、文件以 `0600` 创建，所以风险不是"被读到"，而是①别的账户抢先建同名目录/软链（预创建抢占）②`/tmp` 清理器把 `session-secret.key` 删掉，导致所有会话一起失效。建议 `/home/USER/liuyao-sec`（`0700`）
- 上传后目录建议：`755`；文件：`644`

## 2. 上传

1. 先构建前端：

   ```powershell
   cd liuyao-frontend
   pnpm install
   pnpm build
   ```

2. 在项目根目录组装部署包：

   ```powershell
   pwsh -File deploy/build.ps1
   ```

   产物：
   - `deploy/public_html/`：可直接上传的站点根目录
   - `deploy/liuyao-agent-public_html.zip`：压缩包（**不含任何密钥配置**）

3. 把 `public_html/` 里的**内容**上传到虚拟主机的站点根目录（通常是 `public_html/`）。不要上传成 `public_html/public_html/`。

4. 包内**没有** `agent-config.local.php`，只有模板 `agent-config.example.php`。密钥要在主机上单独放到 Web 根之外（见下一节），这样即使压缩包被转发也不会连带泄露 key。

## 3. 配置 Key（必须放在 Web 根目录之外）

`LlmProxy` 与 `LiuyaoAgent` 共用 `src/Agent/ModelSettings.php`，查找顺序一致（第一个存在的文件生效）：

1. 环境变量 `LIUYAO_CONFIG_FILE`（推荐：主机面板里设，值写绝对路径）
2. **Web 根目录的上一级** `agent-config.local.php`
3. Web 根目录内的 `agent-config.local.php`（兜底，不推荐）

单个键的顺序：环境变量 > 配置文件 > 内置默认值；运行期由请求传入的配置一律忽略。

最稳妥的做法：

- 上传后把 `agent-config.example.php` 复制成 `agent-config.local.php`，填好 `base_url` / `model` / `api_key`；
- 放到站点根目录的上一级，例如：
  - 网站根：`/home/USER/public_html/`
  - 配置：`/home/USER/agent-config.local.php`
- 或放到任意不可通过 URL 访问的位置，并在主机面板设置 `LIUYAO_CONFIG_FILE=/home/USER/conf/liuyao.php`；
- **不要再把 key 打进分享出去的压缩包**；如果历史上分享过带 key 的包，直接到网关轮换 key。

注意：部分共享主机（例如 InfinityFree）通过 FTP 上传到站点根目录上一级时，文件可能不会出现在父目录列表中；此时不要假设父目录配置可用。若 `health` 的 `hasKey` 为 `false`，先把配置放回 Web 根目录，确认 `hasKey=true`，再用 `.htaccess` 保护并验证直接访问被拒绝，之后尽快迁到根目录之外。

配置内容：

```php
<?php
return [
    'base_url' => 'https://silicon.yuuverne.site/magpie/v1',
    'model' => 'coarena/gpt-6-luna',
    'api_key' => 'sk-...', // 只在服务端
    'reasoning_effort' => 'max',
    'max_tokens' => 0, // 0 = 用服务端默认上限（4096，硬顶 8192），不是"不限制"
    'temperature' => 0.3, // 可选
    // 'ca_bundle' => '/home/USER/certs/cacert.pem', // 可选，缺省用 certs/cacert.pem

    // 访问口令（可选）：配了才启用，不配 = 不拦。
    // 哈希用 `php tools/hash-password.php '<口令>' <标签>` 生成，别手写明文。
    // 'access_passwords' => [
    //     'me' => '$2y$12$...',
    // ],
];
```

### 3.1 启用访问口令（可选）

不配 `access_passwords` 时站点行为完全不变；配了以后：**排盘随便用，解卦要口令**。

```bash
# 1) 生成哈希（至少 12 位；标签是给人看的，用来单独吊销）
php tools/hash-password.php '你的长口令' me

# 2) 把输出那一行放进配置文件的 access_passwords，再按第 2 节重新上传配置
# 3) 验证：health 的 gate 应为 true
curl -s 'https://你的域名/llm.php?action=health'
# {"ok":true,"data":{"hasKey":true,"gate":true,"unlocked":false}}
```

要点：

- 换口令 = 换哈希；**删掉某个标签就立刻吊销**用它签出的所有票据（票据里带标签，服务端会核对标签是否还在配置里）。
- 票据默认 30 天（`LIUYAO_UNLOCK_TTL` 秒数可调），只存在浏览器 `localStorage`，只走 `X-Liuyao-Unlock` 请求头。
- 同一 IP 连续 5 次错口令锁 1 小时。因为线上 `X-Forwarded-For` 可伪造（见 SECURITY-CHECKLIST 第 10 条），**锁定挡不住换 IP 的爆破**，口令长度才是关键。
- 忘记口令/想全站下线解卦：把 `access_passwords` 整段删掉（门关）或换哈希（旧票据全废）。

## 4. 目录保护

`deploy/htaccess.txt` 会被复制成站点根目录的 `.htaccess`，它会：

- 关闭目录列表；
- 拒绝直接访问 `certs/`、`kb/`、`src/`、`skills/`、`tests/`、`tools/`、`data/`、`liuyao-frontend/`、`.git/`、`.plan/`；
- 拒绝直接访问任何 `agent-config*`（含 `.php`、`.bak`、`.old` 等变体）、所有 `*.md` 与旧入口 `agent.php`（含 `agent.old.php` 之类改名副本）；
- 加 `Referrer-Policy`、`X-Frame-Options`，并 `Header always unset X-Powered-By`（入口代码已 `header_remove`，这里再兜一层）。`X-Content-Type-Options` **刻意不在这里设**：三个入口都已 `header()` 过 nosniff，这里再设一条就是 `nosniff, nosniff`（#45 实测）；`setifempty` 也救不了，带 `always` 时它查的是 `err_headers_out` 表，而 PHP 写的是 `headers_out` 表。

**这套 `.htaccess` 只管得到 PHP**。线上是 openresty → Apache 两层：首页 HTML 和 `/assets/*` 由前置 nginx 直接返回，请求根本不进 Apache，所以 `.htaccess` 里的头对它们无效（实测：`/` 一条安全头都没有，`/api.php` 有 —— 见 issue #45）。所以安全头要分三层补齐：

| 层 | 覆盖什么 | 在哪配 |
|---|---|---|
| `.htaccess` / PHP `header()` | `/api.php`、`/tools.php`、`/llm.php` | 本仓库，已生效 |
| 首页 meta CSP | `script-src` / `style-src` / `connect-src` / `object-src` / `base-uri` / `form-action` | `liuyao-frontend/src/lib/csp.ts`，**build 时**由 `vite.config.ts` 注入到 `dist/index.html` |
| 前置代理响应头 | `X-Frame-Options`、`Strict-Transport-Security`、`frame-ancestors` | `deploy/nginx-security-headers.conf`，需要主机面板/代理权限 |

meta CSP 有两个天生的限制，别指望它顶上：`frame-ancestors` 经 meta 下发会被浏览器**忽略**（所以 `csp.ts` 里刻意不写），`Strict-Transport-Security` 也只能靠响应头。防点击劫持和防首跳降级都必须在前置代理层做——如果主机不给你改 nginx，这两项就是做不到，不要写成"已加固"。

自检：`pwsh -File tests/security_headers_live.ps1`（默认打线上域名）。它区分硬失败（我们能控制的：首页有没有 CSP、有没有内联脚本、nosniff 是不是重复了两条）和提示（需要代理权限的：XFO/HSTS）；如果被宿主机 WAF 的挑战页拦住，会以退出码 **2** 明说"没验到"，而不是报假失败。

包内 `index.php` 只做 `302 -> /index.html`，用于兼容仍然优先执行 `index.php` 的旧主机。

上线后逐一验证：

```text
https://你的域名/kb/chunks.json      -> 404
https://你的域名/src/Agent/LlmProxy.php -> 404
https://你的域名/certs/cacert.pem    -> 404
https://你的域名/agent-config.local.php -> 403/404
https://你的域名/agent.php           -> 404
```

如果站点是纯 Nginx 或 `.htaccess` 不生效，必须在主机面板里对上述路径加 deny 规则，不能只依赖文件权限。

顺手把 `server_tokens off;` 打开：默认响应头里的 `Server: openresty/1.x.x` 会把反代版本报给扫描器（本次渗透的记录里就带着这一条）。

## 5. 冒烟测试

按顺序测：

```text
GET  /api.php                     -> 返回一张排盘 JSON
GET  /api.php?action=session      -> 返回会话令牌（token / expires_at）
GET  /tools.php?action=stats      -> 带 X-Liuyao-Token：chunks / terms / books 三个计数
                                     注意这个接口只读 kb/manifest.json，耗时对它没有判别力——
                                     它慢只可能是 manifest 缺计数（旧产物）。要确认派生文件
                                     生效，看下面 POST get_facts / read_reference 的耗时
GET  /llm.php?action=health       -> {"ok":true,"data":{"hasKey":true}}（只回布尔，不回模型名/推理档位/网关地址）
POST /llm.php                     -> 带令牌 + 一次最小 messages 请求，确认网关可达
```

`/llm.php?action=health` 只返回 `hasKey` 这一个布尔字段：不回 `api_key`，也不回 `model` / `reasoning_effort` / `base_url`（这三项属于服务端配置，对外只会扩大指纹）。`/tools.php` 与 `/llm.php` 的所有请求都要带 `X-Liuyao-Token`（前端会自动换取并带上）。三个入口都不再回 `X-Powered-By`（该头会暴露 PHP 版本）。

如果 `health` 返回 `hasKey=false`，优先检查配置文件位置和 PHP 进程是否有读权限。

### 5.1 响应完整性（宿主机可能往响应尾部注入东西）

```bash
php tools/response-integrity.php https://你的域名
```

它看三处：`/api.php` 的首个完整 JSON 之后必须只有空白；`/` 的 `</body>` 与 `</html>` 之间必须只有空白、正文不得出现 `host.coms.su` / `Host Provided By` / `ShanHuYun`、`</html>` 之后必须一个字节都没有。退出码 `0` 干净 / `1` 发现注入 / `2` 没验到（含被主机 WAF 挑战页拦住）。

**`2` 不是干净**：这台主机常把请求挡到一张 200 返回的 JS 挑战页，脚本会标成 `[SKIP]`。看到一串 SKIP 的结论是"这次没验到"。

要真正验到 HTML 侧，得先过 JS 挑战。脚本支持两种凭据来源（都不内置密钥）：

```bash
# 1) 直接给 cookie 值（裸值 / __test=xxx / 整串 a=b; c=d 都认）
LIUYAO_TEST_COOKIE=xxxx php tools/response-integrity.php https://你的域名

# 2) 向 cookie-bridge 领（本地按 expires 缓存，不每次消耗 key 次数）
LIUYAO_COOKIE_BRIDGE_URL=https://cookie.yuuverne.site/cookie \
LIUYAO_COOKIE_BRIDGE_KEY=cbk_xxx \
php tools/response-integrity.php https://你的域名
```

输出第二行会打印 `Cookie：<来源>`。没配凭据时是「无（未配置凭据，大概率只能拿到挑战页）」，那时看到 SKIP 就能确定是**没凭据**而不是网络问题。默认 UA 是 Chrome 串（这类主机的 CDN 层按 UA 拦，不带 UA 直接 520），`LIUYAO_TEST_UA` 可覆盖。

为什么值得单独一测：注入进 `/api.php` 的字节会让标准 `JSON.parse` 直接失败，前端之所以还能跑，是因为 `parseJsonLoose` 在兜底；而注入进 HTML 的 `<script>` 是在**站点 origin 内执行**的。根因与迁移验收清单见 [`HOST-MIGRATION.md`](HOST-MIGRATION.md)。

## 6. WAF / JS Challenge

站点当前有 `aes.js` 的 JS challenge（`?i=1`）。正常浏览器进入页面后会拿到 cookie，同源 XHR 一般可以继续。

如果出现：

- `/api.php`、`/tools.php`、`/llm.php` 返回 challenge HTML 而不是 JSON；
- 或 POST 被 WAF 拦截；

需要在主机/WAF 面板把这三个路径加入白名单，或对它们关闭 JS challenge。不要关闭整站防护。

### 宿主向 JSON 末尾追加广告

InfinityFree / iFastNet 一类免费主机可能在 `tools.php` 的合法 JSON 后追加一小段广告 HTML。前端已经用 `parseJsonLoose` 做容错：先正常 `JSON.parse`，失败时从第一个 `{` / `[` 开始做括号配对，截出第一段完整 JSON，再忽略尾部 HTML。`/llm.php` 与 `/api.php` 也走同一解析器。

这类注入是宿主行为，不是工具业务错误；如果广告内容较长或包含 JavaScript，仍应尽量换用不带广告注入的主机，或在面板关闭注入。上线后可用 `tools.php` 返回一个较大的 `lookup_rule` 结果，确认前端仍能继续工具循环。

## 7. 运行链路

```text
浏览器
  ├─ POST /tools.php  {tool, args, case}
  │    ├─ cast_chart / inspect_chart
  │    ├─ resolve_yongshen / get_facts
  │    ├─ lookup_rule / search_references / read_reference
  │    ├─ audit_draft / submit_report
  │    └─ 服务端返回 {ok, summary, data, refs, next, warnings}
  ├─ POST /llm.php   {messages, tools, tool_choice}
  └─ 本地 save_draft / ask_user 只改浏览器里的 case
```

- `tools.php` 与 `llm.php` 都是**无状态**的；case 由浏览器持有（只有"检索过哪些参考片段"记在服务端会话里）。
- 限额都走环境变量：`LIUYAO_MAX_REQ_PER_SESSION`（默认 40）、`LIUYAO_MAX_REQ_PER_HOUR_IP`（默认 60）、`LIUYAO_MAX_TOKENS_PER_IP_DAY`（默认 0 = 不限）、`LIUYAO_MAX_TOKENS_GLOBAL_DAY`（默认 0 = 不限）、`LIUYAO_MAX_TOOL_CALLS_PER_SESSION`（默认 240）、`LIUYAO_MAX_TOOL_REQ_PER_MIN_IP`（默认 60）、`LIUYAO_MAX_KB_CHARS_PER_SESSION`（默认 40000 字符）、`LIUYAO_MAX_KB_READS_PER_SESSION`（默认 40 次）。这些**计数/预算类**维度设成 `0` 表示不限，不是“回退默认值”；请求体硬上限（输入字符数、消息条数、工具数、payload 字节、输出 token）则是“越小越严”，设 0 只会把请求卡死。token 预算采纳“预留 → 上游 → 结算”：并发不会超发，上游失败会把预留退回；但它只是本地估算，真实账单仍以网关为准。
- **注意日预算默认是 0（关闭）**：不配置就等于本地没有日消费上限，必须靠网关侧日预算兜底（`SECURITY-CHECKLIST.md` C 段）。想开本地这层，建议起始值 `LIUYAO_MAX_TOKENS_PER_IP_DAY=2000000`、`LIUYAO_MAX_TOKENS_GLOBAL_DAY=2000000`（单次完整解卦约 2~7 万 token，这个值约合几十次；按实际频次调，不是代码下限）。
- `llm.php` 的 `set_time_limit(240)` 在共享主机上可能被面板限制；如果单次请求被 30/60 秒切断，需要把面板的超时时间调高。
- **配额计数存在哪**：`src/Security/Quota.php` 的计数/预算统一走 `QuotaStore`，默认（`LIUYAO_QUOTA_BACKEND` 未设或 `auto`）优先用 SQLite：`$LIUYAO_SEC_DIR/quota/quota.sqlite`（另带 SQLite 自己的 `-journal`/`-wal` 临时文件与 `quota.sqlite.init.lock`）。这个路径**必须在 Web 根之外**，和会话/密钥同一套要求。`LIUYAO_QUOTA_BACKEND=file` 可回退成原来的 `*.json`（老主机没装 `pdo_sqlite`、目录只读时 `auto` 会自动回退，并写一条 `error_log`）；显式写 `sqlite` 打不开库会直接报错，不静默降级。**迁移不需要导数据**：这些计数都是滚动窗口（小时/分钟/自然日/并发槽位），冷启动从 0 开始是正常状态。
- **部署包里不要有配额库**：`deploy/build.ps1` 只整目录复制仓库的 `data/`（目前里面只有 `gua.json`），而配额库默认不在仓库里，所以在 `$LIUYAO_SEC_DIR/quota` 下——正常打包不会带上。**但如果本地调试时把 `LIUYAO_SEC_DIR` 指到了仓库的 `data/`**，打包前要手工清掉 `data/quota/*.sqlite*`（含 `-wal` / `-shm` / `*.lock`），否则会把开发机的计数和 `*.json` 一起打进包。

### 7.1 真实客户端 IP（`LIUYAO_TRUSTED_PROXIES`）

所有"按 IP"的限额（签发、请求、工具、令牌的 IP 绑定）都以**真实客户端 IP** 为键。线上是 openresty → Apache 两层，PHP 看到的 `REMOTE_ADDR` 是前置代理的地址（通常 `127.0.0.1`）。这里有两种**后果完全不同**的失败，别混为一谈：

| 代理的配置 | 客户端伪造 `X-Real-IP` 会怎样 | 后果 |
|---|---|---|
| 两个头都按模板覆盖 | 伪造值被覆盖掉 | 正常 |
| 只覆盖 `X-Real-IP` | 伪造的 `X-Real-IP` 被覆盖，`ip` 仍正确；但任何访客发一个**不可信且矛盾**的 `X-Forwarded-For: 9.9.9.9` 就能逼出 `conflict` | 没人伪造时正常；有人伪造即退化成全站单桶 |
| 只覆盖 `X-Forwarded-For` | 伪造的 `X-Real-IP` 与 XFF 右端对不上 → `conflict` | 退化成**全站单桶**（`source=conflict`，可观测） |
| **两个头都没覆盖（最容易犯）** | 伪造值原样透传，单头即被采信 | **每个访客都能自选 IP**，按 IP 限额与令牌绑定一起被绕过 |
| 不传任何头，客户端也没伪造 | — | 退化成全站单桶（`source=remote`） |

第四行是重点：**nginx 默认把客户端自带的请求头原样转发给上游**。所以"没写 `proxy_set_header X-Real-IP`"不是"没有头"，而是"客户端想写什么就是什么"。这种形态的后果是"谁都能自选 IP"，而且不可观测——攻击者拿到的是一个看起来完全合法、还是他自己挑的 IP。

> 关于第二、三行：代码会让两个头互相校验，但**这条兜底只在至少覆盖了一个头时才成立**。一行 `proxy_set_header` 都不写时，两个头都是客户端透传的，客户端只发一个就会被采信，互校根本不触发。别把"有互校"当成"可以不配"。

> **线上实测（2026-12-03）**：这台主机还会在 PHP 之前就把客户端自带的 `X-Forwarded-For` 写进 `REMOTE_ADDR`。结果 `ClientIp` 看到的是 `source=remote`、`remote_trusted=false`，`ip` 却是客户端自选的 `5.6.7.8`——代码侧的"`REMOTE_ADDR` 不可伪造"前提被宿主推翻。请求 `GET /tools.php?action=ip` 时带 `X-Forwarded-For: 5.6.7.8`，如果返回的 `ip` 跟着变成 `5.6.7.8`，就说明主机在采信客户端 XFF；此时按 IP 的限额、令牌 IP 绑定、session 预算全部可被轮换 XFF 绕过。根治只能在主机/前置代理层覆盖并剥离客户端 XFF（见下文验证步骤），代码改不了。

代码侧只决定"信谁"，另一半在主机配置：

| 层 | 配置 |
|---|---|
| nginx / openresty | 转发到 Apache 的 `location` 里写 `proxy_set_header X-Real-IP $remote_addr;` **和** `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`（`deploy/nginx-security-headers.conf` 末尾有可粘贴的完整块，端口按实际改） |
| Apache | 一般**不用**开 `mod_remoteip`：让 PHP 侧用 `ClientIp` 统一解析，两套机制同时改写 `REMOTE_ADDR` 反而互相打架。面板强制启用时见下面的注 |
| PHP（本仓库） | `LIUYAO_TRUSTED_PROXIES`：逗号分隔的 IP/CIDR，默认 `127.0.0.1,::1`（只信回环）。设成空串表示谁都不信 |

**代码不无条件相信 `X-Real-IP` / `X-Forwarded-For`**：这两个头客户端可以自己写。只有 `REMOTE_ADDR` 落在可信列表里才看代理头，否则一律用 `REMOTE_ADDR`；`X-Forwarded-For` 从右往左取第一个不可信的跳（左边是客户端能伪造的部分）。

**再加一层互校**：既然"可信代理"不等于"代理配对了"，那就让两个头互相校验——**都在却指向不同 IP 时，两个都不用**，退回 `REMOTE_ADDR` 并标 `source=conflict`。

三个必须知道的性质（否则会误判、甚至误配）：

- **只写一行和一行都不写，是两种方向不同的事故**。一行都不写 = **完全绕过**（谁都能自选 IP，攻击者可以无限用）；只写一行 = **可被打瘫**（任何访客发一个不可信且矛盾的头就能把全站压进同一个桶，他一个 IP 就能把请求桶 `60/小时` 或工具桶 `60/分钟` 吃光，正常用户全 429）。所以别把它们排序，直接照模板写两行。
- **多级代理只有"内层直接面对客户端"的写法才成立**。`proxy_set_header X-Real-IP $remote_addr;` 里的 `$remote_addr` 是**这一层 TCP 对端**的地址：中间还有一跳时，内层写进去的是**那一跳的地址**，而 `$proxy_add_x_forwarded_for` 追加的右端也是同一个地址，两者恒等。于是：
  - 该地址**在** `LIUYAO_TRUSTED_PROXIES` 里（同机两级就是这种）→ XFF 右端被跳过、取到真实客户端 ≠ `X-Real-IP` → 判 `conflict`；
  - 该地址**不在**里（异机内网/公网反代）→ 两个头都等于中间跳地址 → **不报错**，`source=real_ip`、`ip` 是那个中间跳，所有人塌缩成同一个桶，**只能靠 `?action=ip` 看出来**。

  有中间跳时，内层**只转发外层已经写好的值**，不要重新取 `$remote_addr`：

  ```nginx
  # 内层（最靠近后端的那一跳）
  proxy_set_header X-Real-IP         $http_x_real_ip;          # 转发，不是覆盖
  proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
  ```

  并把中间跳的地址加进 `LIUYAO_TRUSTED_PROXIES`（否则 XFF 从右往左会在它那里停住）。
- **"`ip` 是公网地址就说明通了"这条只能当粗判**。如果中间跳自己是公网 IP（云负载均衡、反代集群），塌缩后 `ip` 恰好也是公网地址，会被误判为正常。**可靠的做法是拿两种出口对比**：手机热点和家宽各请求一次 `/tools.php?action=ip`，两次的 `ip` 必须不一样，且都等于各自的真实出口 IP。

**怎么验证配好没有**——一次请求就能看出来：

```text
GET /tools.php?action=ip        （需要 X-Liuyao-Token）
{"ok":true,"data":{"ip":"198.51.100.7","source":"real_ip","remote":"127.0.0.1","remote_trusted":true}}
```

先做一次**伪造头**测试（比"IP 像不像公网"可靠得多）：

```text
GET /tools.php?action=ip
X-Forwarded-For: 5.6.7.8
```

返回的 `ip` 必须仍是真实出口，**不能**变成 `5.6.7.8`。跟着变就说明主机在采信客户端 XFF：立刻停用按 IP 的限额假设，并按上面的主机侧方案修。若 `ip` 不变，再看正常请求：

- `ip` 是一个**不像内网/回环的公网地址** → **大概**通了（单跳代理下成立）。中间还有一跳代理时这条会误判，见上面第三条性质，用"两种出口对比"确认；
- `ip` 是 `127.0.0.1` / `10.x` / `192.168.x` 且 `remote_trusted=true` → 代理没把真实 IP 传下来，所有按 IP 的限额正在全站共享一个桶；
- `source=conflict` → 两个头对不上：要么有一层没按模板覆盖，要么中间还有一跳可信代理没加进 `LIUYAO_TRUSTED_PROXIES`。这种情况已经退回 `REMOTE_ADDR`（不放行），但也没有区分度，**应当纳入监控**——持续出现 `conflict` 就说明配置错了；
- `source=fallback` → 头传了但值不合法（或整条链都是可信代理），已退回 `REMOTE_ADDR`；
- `remote_trusted=false` → `LIUYAO_TRUSTED_PROXIES` 没把代理地址算进去（比如代理在内网另一台机器上）。

三种少见但要认得的形态：

- **双栈**：如果 `REMOTE_ADDR` 呈成 `::ffff:127.0.0.1` 这种 IPv4-mapped 形式，它**不匹配**默认的 `127.0.0.1`，会被当成不可信 → 静默退化成单桶。`?action=ip` 会显示 `remote_trusted=false`，此时把 `::ffff:127.0.0.1` 显式加进 `LIUYAO_TRUSTED_PROXIES`。
- **刚上线时旧会话会全部失效**：令牌绑的是 IP，一旦 `ip` 从 `127.0.0.1` 变成真实客户端，所有已签发的 token 会以 `TOKEN_IP_MISMATCH` 被拒。重签即可（前端会自动换），但要知道这不是故障。
- **`remote` 会原样回显代理地址**（通常是 `127.0.0.1`），这是有意为之，否则运维没法判断代理在哪一层。

> 如果面板强制开了 `mod_remoteip`：配 `RemoteIPHeader X-Forwarded-For` + `RemoteIPInternalProxy 127.0.0.1`（语义与 `ClientIp` 一致，都是取最右侧不可信跳），**不要**用 `RemoteIPHeader X-Real-IP`——那等于直接采信一个可以被客户端写满的单值头。开了之后 `REMOTE_ADDR` 已经是真实客户端，`ClientIp` 会自然退回 `REMOTE_ADDR`，此时 `source=remote` 但 `ip` 是公网地址，属于正常——**前提是伪造 XFF 不会改变这个 `ip`**。如果 `RemoteIPInternalProxy` 没把前置代理列全，`mod_remoteip` 会信客户端 XFF，结果就是上面的实测形态；用伪造头测试确认，别只看 `source=remote`。也**不要**再把代理地址塞进 `LIUYAO_TRUSTED_PROXIES`。

这个端点仍要令牌 + 每分钟限流，不是开放探测口；它只回"服务端看到的你自己"。

## 8. 已排除的旧文件

部署包**不包含**旧单轮 `agent.php`。新前端只使用 `/api.php`（会话令牌 + 排盘）、`tools.php`（Agent 工具）、`llm.php`（模型调用）；前端代码里也没有任何地方再引用 `agent.php?action=plan`（原来的 `useInterpret.ts` 及其 Vite 代理均已删除）。

如果线上仍有旧页面在调用 `agent.php`，请先确认它已经下线，再把旧文件从站点根目录移除。

## 9. 上线后检查清单

逐项版见 [`SECURITY-CHECKLIST.md`](SECURITY-CHECKLIST.md)（含“不满足时怎么办”）。线上复测可以一条命令跑：

```powershell
pwsh -File tools/retest-security.ps1 -BaseUrl https://你的域名
```

最小人工核对：

- [ ] 首页能打开，排盘正常
- [ ] `/llm.php?action=health` 只返回 `{"ok":true,"data":{"hasKey":true}}`（无 model / reasoning_effort / base_url）
- [ ] `/tools.php?action=stats` 带令牌返回 KB 计数（无令牌返回 401）
- [ ] 带令牌 `POST /tools.php`（`search_references` 或 `read_reference`）在 200ms 内返回；几百 ms 说明 `kb/meta.json` / `kb/offsets.json` 没上传，正在退回整读 5.7MB（功能正常但慢）。`stats` 看不出这件事
- [ ] 问一次「今晚几点出门跑步比较合适」，能看到 tool trace
- [ ] trace 里出现 `search_references`，最终稿「依据」有 `[S#]`
- [ ] `audit_draft` 通过后才出现 `submit_report`
- [ ] 直接访问 `kb/`、`src/`、`certs/`、`agent-config.local.php`、`agent.php` 都是 404
- [ ] 站点根目录里**没有** `agent-config.local.php`（key 在根目录之外或走 `LIUYAO_CONFIG_FILE`）
- [ ] 响应头里没有 `X-Powered-By`
- [ ] 刷新页面后不会把 API Key 写进 localStorage / sessionStorage / URL
- [ ] 网关侧已完成：旧 key 轮换、出口 IP 绑定、模型白名单、日预算（见 `SECURITY-CHECKLIST.md` C 段）
