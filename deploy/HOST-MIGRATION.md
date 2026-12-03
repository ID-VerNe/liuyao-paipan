# 宿主机迁移清单（响应注入 / 完整性）

> 对应 issue #40。这份文档不是"将来有空再换主机"的备忘，而是**当前就存在**的问题说明：
> 现用主机（ShanHuYun 免费虚拟主机）会在每份响应返回前追加一段第三方 HTML/JS，
> 我们发的字节和用户收到的字节不是同一份。

## 1. 问题是什么

宿主机在响应尾部追加一段内容，页脚署名 `Host Provided By ShanHuYun Free Hosting`，
链接指向 `http://host.coms.su/`。三个直接后果：

1. **`/api.php` 的 JSON 被破坏**：`Content-Type` 仍是 `application/json`，正文末尾却多了几十
   到几百字节，标准 `JSON.parse` 直接抛 `Unexpected non-whitespace character after JSON`。
   前端能跑，只是因为 `liuyao-frontend/src/lib/parseJson.ts` 里的 `parseJsonLoose` 在吞掉这段脏数据。
2. **HTML 里被注入 `<script>`**，而且**在站点 origin 内执行**。当前这段脚本只做"删掉自己的广告链"，
   但同一条通道可以下发任意代码：读卦盘、读用户提问、读内存里的 `X-Liuyao-Token`、
   替用户发 `/llm.php`（那是花我们 key 的接口）。
3. **注入是动态的**：同一接口连续请求的字节数不一致（实测 4152 / 4167 / 4176 / 4188），
   不是静态缓存，也不是我们自己的模板。

加固（CSP、安全响应头、nosniff）对它无效：注入发生在我们的响应**离开之后**，
而 CSP 是浏览器端策略，管不了"响应里本来就有这个 `<script>`"。只要还留在这家主机，
这一层就解不掉。

## 2. 怎么自证"现在到底有没有"

```bash
php tools/response-integrity.php https://你的域名
```

判据是**尾部 + 正文特征 + `</body>`/`</html>` 之间**，不是"能不能解析"：

| 端点 | 期望 |
|---|---|
| `/api.php` | 首个完整 JSON 之后**只有空白** |
| `/api.php?action=session` | 同上 |
| `/tools.php?action=stats` | 同上（401 也是 JSON，照样校验） |
| `/` | `</body>` 与 `</html>` 之间只有空白，`</html>` 之后**什么都没有**，正文不得出现 `host.coms.su` / `Host Provided By` 等特征 |

> 线上实测宿主机把广告塞在 `</body>` 与 `</html>` **之间**，只查 `</html>` 之后会假绿。
> `tools/response-integrity.php` 现在同时扫正文特征与 `</body>`/`</html>` 之间，仍要以它的退出码为准。

退出码：`0` 干净 / `1` 发现注入或响应被改动 / `2` 没验到（网络不通、CA 没配、被主机 WAF 挑战页拦住）。

> **`2` 不等于干净。** 这台主机常把请求拦到一张 200 返回的 JS 挑战页（引用 `/aes.js`），
> 脚本会把它标成 `[SKIP] 挑战页`。看到 4 个 SKIP 时结论是"这次没验到"，不是"没问题"。
> 想稳定验，就得在浏览器里过一次挑战，或用不受挑战的出口。

本地 PHP 没有系统 CA 时（Windows 常见）会报 `unable to get local issuer certificate`，
用仓库已有的环境变量指定证书包，**不要**关掉证书校验——那等于让一个连对端身份都没验证的
连接来回答"内容有没有被改过"：

```powershell
$env:LIUYAO_CA_BUNDLE = 'C:\path\to\cacert.pem'
```

## 3. 迁移后必须逐项验

换主机本身不产生价值，**验收才算**。按顺序做，任何一条不过就别切流量。

### A. 完整性

- [ ] `php tools/response-integrity.php https://新域名` 退出码为 `0`
- [ ] `/` 的 `</body>` 与 `</html>` 之间只有空白，`</html>` 之后**一个字节都没有**（不是"差不多"，是 0 字节）
- [ ] `/` 正文里没有 `host.coms.su` / `Host Provided By` / `ShanHuYun`（注入可能不在尾部）
- [ ] `/api.php` 的尾部是 `}`，且**严格** `JSON.parse` 成功（不是 `parseJsonLoose`）
- [ ] `/tools.php`、`/llm.php` 同样验一遍
- [ ] 连续请求 10 次，字节数**完全一致**（有随机 token 的接口按字段比较，不比总字节）

### B. 静态资源与缓存

- [ ] `/assets/*` 带 `Content-Type` 正确（`.js` → `text/javascript`，`.css` → `text/css`）
- [ ] 首页 `Cache-Control` 是 `no-cache`（或 `max-age=0, must-revalidate`），**不能是 30 天 `max-age`**：`index.html` 不是指纹文件名，长缓存会让新部署对老访客不可见；也不能 `no-store`（体感会明显变慢）。`/assets/*` 指纹文件继续长缓存。
- [ ] `/assets/*` 有 `X-Content-Type-Options: nosniff`（**一条**，不是两条）

### C. 安全响应头（迁移后要重新确认，新主机不会自动继承）

- [ ] `/` 上有 `Content-Security-Policy`（含 `frame-ancestors`）
- [ ] `/` 上有 `X-Frame-Options` 与 `Referrer-Policy`
- [ ] `/api.php` 上 `X-Content-Type-Options: nosniff` **只有一条**
- [ ] 没有 `X-Powered-By`
- [ ] 复测命令：`pwsh -File tests/security_headers_live.ps1 -BaseUrl https://新域名`

### D. 运行环境

- [ ] `php -v` ≥ 8.2，且装了 `curl`、`mbstring`、`json`
- [ ] `LIUYAO_SEC_DIR` 在**站点根之外**（`/api.php` 会主动拒绝根内目录）
- [ ] 真实客户端 IP 通了：`GET /tools.php?action=ip` 的 `ip` 是真实出口；再带
      `X-Forwarded-For: 5.6.7.8` 请求一次，`ip` **必须仍然是真实出口**、不能变成 `5.6.7.8`。
      如果跟着变，说明主机在采信客户端 XFF，按 IP 的配额与令牌绑定全部失效（三层配法见 `DEPLOY.md` 7.1）
- [ ] `/api.php` 与 `/tools.php` 的 429 真的会触发（临时把限额调小验一次）
- [ ] `/llm.php` 能连通网关（`GET /llm.php?action=health` 回 `hasKey:true`，再实跑一次解卦）

### E. 旧入口

- [ ] `/agent.php` 返回 404（历史脚本不该在线）
- [ ] `/kb/` 与 `/data/` 不可直接下载（放站点根之外，或靠拒绝规则）
- [ ] 主机没有"自动给所有站点插广告/统计"的开关（有的面板可以关；先去面板确认，
      关掉之后仍要用 A 段再验一遍——**要求是尾部 0 字节，不是"少一点"**）

## 4. 迁移前（过渡期）我们做了什么 / 没做什么

**做了**：

- `parseJsonLoose` 保留兜底，但**不再静默**：尾部有多余字节时 `console.warn` 一条，
  带长度和一小段前缀，并指向本文档。原来悄悄吞掉，等于把"响应完整性问题"伪装成
  "前端一直好好的"。
- `php tools/response-integrity.php` 作为可重复的判据（`tests/integrity_detector.php`
  在 CI 里验证这个判据本身没写错：干净站点必须过、注入站点必须红、挑战页必须报"没验到"）。

**没做（也做不了）**：

- 服务器端"收尾校验后重新输出"治不了这个问题：注入发生在我们的响应离开主机之后。
  唯一能在传输层抵消的办法是在**代理层重写响应**（反向代理剥掉尾部并重算
  `Content-Length`），而免费主机不给这一层。
- 前端做完整性校验（比如比对签名）能发现被改，但**不能阻止**——脚本已经在 origin 内跑过了。

## 5. 一句话结论

这不是"配置没调好"，是**宿主机的行为**。代码这边能做的只有在发现问题时不再装看不见；
真正的修复是换一家不在响应里动手脚的主机，并按第 3 节逐项验收。
