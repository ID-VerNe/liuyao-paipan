# 安全上线检查清单

这份清单对应 issue #3 的七步整改。它的用途是：**换个人来部署时，也能自己判断“这次上线到底安不安全”**，不用回头读 PR 历史。

分三块：

| 阶段 | 谁来做 | 大概耗时 |
|---|---|---|
| A. 部署前（构建侧） | 打包的人 | 2 分钟，全是命令 |
| B. 部署后（线上侧） | 上线的人 | 3 分钟自动 + 5 分钟手工 |
| C. 只能由 key 所有者做的事 | 有网关账号的人 | 10 分钟，一次性 |

---

## A. 部署前（构建侧）

在项目根目录跑：

```powershell
pwsh -File tests/security_package.ps1     # 打包与扫描器的自动化测试
php tests/security_core.php
php tests/security_budget.php
php tests/test_cases.php
php tests/verify_64gua.php
php tests/verify_classic_cases.php
php tests/security_agent_config.php
pwsh -File tests/security_llm_e2e.ps1
pwsh -File tests/security_tools_e2e.ps1
pwsh -File tests/security_headers_e2e.ps1
pwsh -File tests/security_scan.ps1        # 扫描器的“应命中 / 不应误报”双向测试
pwsh -File tools/scan-secrets.ps1         # 被 git 跟踪的文件里有没有疑似真 key
pwsh -File deploy/build.ps1               # 组装 deploy/public_html + zip
```

全部要 exit 0。然后核对产物：

| 检查 | 期望 | 不满足时怎么办 |
|---|---|---|
| `deploy/public_html/` 里有没有 `agent-config.local.php` | **没有**（只有 `agent-config.example.php` 模板） | `build.ps1` 会自己拒绝；如果手工塞进去了，删掉再打 |
| 有没有旧入口 `agent.php` / `agent.old.php` / `agent.bak.php` | **没有** | `verify-package.ps1` 按 `agent*.php` 拦，报 `不应打包的旧入口` 就删掉 |
| `certs/cacert.pem` | **在包里**（Mozilla 公开根证书，203KB，不含私钥） | 缺了会导致 HTTPS 上游校验失败，或被迫关校验——补回来 |
| zip 是否生成 | `deploy/liuyao-agent-public_html.zip` 存在且是这次构建的 | `verify-package.ps1` 失败会让构建中止，先修它 |
| `scan-secrets.ps1` | `扫描文件 N 个，未发现疑似密钥` | 有 `[HIT]` 就逐个确认：真 key 立刻换掉并从历史里清；dummy 才考虑加白名单（白名单只放已知测试值） |

> 打包产物里的 `agent-config.example.php` 是模板，占位值是 `CHANGE_ME`，**不是**真 key；它进包是故意的，方便部署方复制。

---

## B. 部署后（线上侧）

### B1. 自动复测（3 分钟）

```powershell
pwsh -File tools/retest-security.ps1 -BaseUrl https://你的域名
# 证书还在磨合、临时自签时：
pwsh -File tools/retest-security.ps1 -BaseUrl https://你的域名 -SkipTlsCheck
```

脚本只发 GET 与一次故意非法的 `POST /api.php`；对 `/llm.php` 只做 `GET ?action=health`，**不 POST 任何请求**，所以不消耗模型额度。它检查 24 项核心断言（另加 11 条受保护路径检查，默认开启，本地自测可用 `-SkipPathChecks` 跳过）：

| 组 | 检查 |
|---|---|
| 入口 | `/api.php` 200 + JSON；`?action=session` 200 且带 token |
| 响应头 | `/api.php`、`/api.php?action=session`、`/llm.php`、`/tools.php` 都**没有** `X-Powered-By`；`/api.php` 的 `X-Content-Type-Options` **只有一条**（PHP 与 `.htaccess` 都下发的时代出现过 `nosniff, nosniff`） |
| 首页头 | 首页 HTML 里有 `<meta http-equiv="Content-Security-Policy">`，`script-src 'self'` 不带 `'unsafe-inline'`，且首页**没有内联 `<script>`**（否则会被自己的 CSP 挡掉）；`/host-cleanup.js` 可访问。`X-Frame-Options` / `HSTS` 属前置代理层，缺了不算失败但要在清单里记一笔——`pwsh -File tests/security_headers_live.ps1` 会自动分档，被宿主机 WAF 拦住时退出码 2（明说没验到，不报假失败） |
| health | `data` 只有 `hasKey` 一个键，值是布尔；不含 `model` / `reasoning_effort` / `base_url` / `PHP/8.x` |
| tools | `stats` 无令牌 401 `UNAUTHORIZED`；带令牌 200 且 `data` 只有 `chunks,terms,books` |
| 引用范围 | `read_reference` 传未检索过的 id → 200 信封 + `REFERENCE_FORBIDDEN`，**不带正文** |
| 取证额度 | 把 `LIUYAO_MAX_KB_CHARS_PER_SESSION` 临时设成 `1`：**第一次**检索就只回 `id/book/section/score`、没有任何 `text`，`warnings` 提示额度用尽（超额那笔一分不记，不是先给再截断）；紧接着 `read_reference` 回 `REFERENCE_FORBIDDEN` 而不是能拿到正文——说明"预算"没另开通道，只是不再登记 ref。再验证次数闸：`LIUYAO_MAX_KB_READS_PER_SESSION=2` 时第 3 次展开回 `REFERENCE_BUDGET`。两项改回后要重启 PHP |
| 错误体 | `POST /api.php` 非法爻值 → 400 `INVALID_COINS`，不含异常原文、类名、源码路径 |
| 限额 | 连续请求 `/api.php` 超过 `LIUYAO_MAX_API_REQ_PER_MIN_IP` 后回 429 `RATE_LIMITED` + `Retry-After: 60`；`POST` body 超过 `LIUYAO_MAX_API_PAYLOAD_BYTES`（默认 8192，即 8KB）回 413 |
| 安全数据目录 | 主机面板里 `LIUYAO_SEC_DIR` **已显式设置**成站点根之外的私有目录（不要用默认的共享 `/tmp`）。注意 `ensureDir` 只对**新建**目录做 `0700`、对新建文件做 `0600`；目录若已存在则不修正权限，`*.lock` 走默认 umask（通常 0644），手动 `chmod -R 700` 一次即可 |
| 目录保护 | `kb/`、`src/`、`certs/`、`data/`、`skills/`、`tests/`、`tools/`、`agent-config.local.php`、`agent.php`、`README.md` 直接访问都是 403/404 |

失败时按下面的对照表处理，**不要**把“脚本报红但站点能打开”当成小事。

| 失败项 | 常见原因 | 怎么办 |
|---|---|---|
| `/api.php` 返回 HTML 而不是 JSON | WAF / JS challenge 把这三个接口也拦了 | 在主机面板把 `/api.php`、`/tools.php`、`/llm.php` 加白名单，只对这三个路径关 challenge，别关整站 |
| `stats` 带令牌 500 | 知识库没构建，`kb/index.json` 缺失 | 本地跑 `node tools/build-kb.mjs` 再重新打包上传；或按部署文档把 `kb/` 一起传 |
| `health` 的 `hasKey=false` | 配置文件没被找到，或 PHP 进程没读权限 | 先确认 `LIUYAO_CONFIG_FILE` 指向的文件存在且 644；再试根目录上一级的 `agent-config.local.php`；最后才考虑放 Web 根并靠 `.htaccess` 拒访 |
| 目录保护有 200 | `.htaccess` 没生效（Nginx 或 AllowOverride 关了） | 必须在主机面板写 deny 规则；文件权限挡不住 URL 访问 |
| 任何一项出现 `X-Powered-By` | 入口代码没生效（旧文件残留） | 确认上传的是这次构建的产物，别是主机上的旧 `api.php` |

### B2. 手工验证（自动脚本覆盖不到的部分，5 分钟）

1. **旧入口确实下线**：`https://你的域名/agent.php` 返回 404。若返回 200，从站点根删掉它——它会把请求体里的 `config` 透传给 `LiuyaoAgent`，等于给外部一个换网关的口子（步骤 5 已让代码忽略该参数，但文件本身也不该在线上）。
2. **限流真的会触发**：临时把 `LIUYAO_MAX_REQ_PER_HOUR_IP=3`，连点几次解卦，确认返回 429 且错误码是 `RATE_LIMITED`，然后改回原值。看到 500/HTML 说明限流路径被 WAF 或错误配置吃掉了。
3. **工具配额真的会触发**：`LIUYAO_MAX_TOOL_REQ_PER_MIN_IP=5`，一次解卦就能打满，确认 429 `RATE_LIMITED`，改回。
4. **（可选）预算熔断**：`LIUYAO_MAX_TOKENS_PER_IP_DAY=1000`，一次请求后确认 429 `IP_BUDGET_EXCEEDED` / 503 `BUDGET_EXHAUSTED`。默认值是 `0 = 不限`，所以不设就不会触发，这是有意的——正因如此才必须由网关侧日预算兜底（D 段第 6 条）。
5. **日志里没有 key**：随便触发一次 `hasKey=false` 的失败请求，看主机错误日志，确认没有 `Bearer sk-…`、没有 `agent-config.local.php` 的内容。代码只记固定文案与异常摘要。
6. **浏览器侧**：刷新页面后，`localStorage` / `sessionStorage` / URL 里都不该出现 key 或 token 之外的敏感值（token 只在内存里，TTL 1800s）。

---

## C. 只能由 key 所有者做的事

这几件代码改不了，必须人去网关后台做：

| 动作 | 为什么 | 做完的标志 |
|---|---|---|
| **轮换 API Key** | 历史上存在“打包时把 `agent-config.local.php` 一起打进去”的版本，任何拿到过旧 zip 的人都可能已有旧 key | 网关后台生成新 key，旧 key 立即吊销；主机上更新配置后 `health` 仍 `hasKey=true` |
| 网关侧绑定出口 IP | 就算 key 再次外流，攻击者从别的 IP 用不了 | 网关只允许站点服务器的出口 IP |
| 网关侧模型白名单 | 防止 key 被拿去跑贵模型 | 只允许这一个 model 名 |
| 网关侧日预算 | 最后一道账：代码里的预算是本地估算，网关侧的才是真账单；**代码默认 `LIUYAO_MAX_TOKENS_*_DAY=0` 即不限**，这一项没有兜底就等于没有预算 | 在网关后台按量设日/月上限，超了直接拒。参考值：个人自用先设 **日 2M token**——单次完整解卦约 2~7 万 token（多轮工具调用 + 每轮重发历史），2M 大约只够 **几十次**解卦，按网关真实用量校准后调整；同时开“额度预警”邮件 |
| 确认分享过的包 | 旧 zip 可能被转发过 | 明确不再分发旧包；新包按 A 段流程产出 |

---

## D. 已知残余风险（写清楚，别假装没有）

1. **启发式扫描不是 DLP（已加强，但仍不是证明）**：`scan-secrets.ps1` 现在覆盖 `sk-` 前缀、AWS key、私钥块（含 PGP/OpenSSH）、`api_key` 赋值、JSON 密钥字段、`.env` 风格赋值、通用 `secret/token/password/credential` 赋值、`Bearer` token，另有“高熵字符串 / Base64 块”两条兜底（带香农熵 ≥3.5 / ≥4.0 与字符类别 ≥3 的门槛，避免把长 URL 和全小写 hash 误报）。`tests/security_scan.ps1` 用临时样本双向验证“该报的报、不该报的不报”。
   **它仍然不能证明“没有密钥”**：字段名不敏感且编码过的短串、分段拼接、二进制文件都可能漏。定位是“降低常见事故”，真正的边界是**不把 key 放进仓库/部署包**（A 段）与**网关侧限制**（C 段）。
2. **预算超发已消除，但仍不是“精确账单”**：`/llm.php` 现在走 `reserveBudget()` → 调上游 → `settleReservation()`：检查与计入在同一个存储事务里完成（SQLite 后端是 `BEGIN IMMEDIATE` 事务，回退到 JSON 文件时是同一把文件锁），并发请求不会同时看到“还没超”而一起放行；上游失败（502）会把预留全额退回，实际 usage 高于/低于预留按差额补退。`tests/security_budget.php` 用 2N 个并发进程验证“预算 N 时只有 N 个通过”。
   **仍然的边界**：本地计数是“按估算预留 + 按返回 usage 校准”，不是网关口统计；进程被杀（没走到 settle）、多机部署、时区跨日边界都可能让本地数字失真；结算时拿不到锁只记日志（宁可少退、不阻断请求，偏严方向）。**真正的硬预算必须在网关侧**（C 段），本地这层只负责把“一次点击打十几次请求”的失控拦住。
3. **工具异常分成“可公开”和“未知”两类**：`src/Agent/PublicToolException.php` 里有一份错误目录（`NO_CHART` / `INVALID_COINS` / `KB_NOT_BUILT` / `BAD_SECTION` / `BAD_REFERENCE` / `REFERENCE_FORBIDDEN` / `REFERENCE_NOT_FOUND` / `REFERENCE_BUDGET`），每个码带固定安全文案、`retryable` 和 `suggested`（如“先 cast_chart”“改用 lookup_rule”），模型能据此自我纠正；没登记过的异常仍然只拿到 `TOOL_FAILED` + `工具执行失败`，原文（含路径、命令、上游返回）只进 `error_log`，未登记码也不会采用调用方给的 `suggested`。**仍要记住**：文案是白名单写死的，不要为了“方便排查”往里加路径或上游原文。
4. **`agent.php?action=plan` 这条死链路已清理干净**：`liuyao-frontend/src/hooks/useInterpret.ts` 已不存在，`vite.config.ts` 的 `/agent.php` 代理已删，`deploy/DEPLOY.md` 里的旧说明已改，`skills/liuyao/references/prompt-template.md` 的措辞已改成“由前端按 SKILL.md 组装”。**`agent.php` 本身仍不要传上线**：历史脚本只要存在就是被扫的入口（B 段 B2.1 要求线上对 `/agent.php` 返回 404），清理死代码不等于可以把它部署出去。
5. **配置查找链已统一并有回归覆盖（不是残余风险）**：`LlmProxy`（`/llm.php`）与 `LiuyaoAgent` 都只通过 `src/Agent/ModelSettings.php` 取配置，查找链是 `LIUYAO_CONFIG_FILE` → 根上一级 → 根内 `agent-config.local.php`。`tests/security_agent_config.php` 里有断言直接比较两者解析出的 `base_url` / `model` / `config_file`，其中一组用例专门覆盖“只有站点根目录配置文件、没有任何 env 覆盖”这种线上最常见形态。如果仍出现“health 正常但解卦用错网关”，先看两边 `config_file` 是否指向同一个文件（`ModelSettings::configFile()` 会记录实际路径）。
6. **日预算默认是关闭的，这条不算已解决**：`Quota` 对所有计数/预算维度沿用 `0 = 不限`，`LIUYAO_MAX_TOKENS_PER_IP_DAY` / `LIUYAO_MAX_TOKENS_GLOBAL_DAY` 默认 `0`，也就是**未配置时本地没有任何日消费上限**（这是 PR #10 为了不打断正常使用刻意保留的默认，本次不擅自改回）。
   **因此**：key 一旦被盗用，代码层不会自己刹车。必须由 **C 段“网关侧日预算”** 兜底；本地这套 reserve/settle 只在“已经设了非 0 值”时起作用。想开本地这层，建议起始值 `LIUYAO_MAX_TOKENS_PER_IP_DAY=2000000`、`LIUYAO_MAX_TOKENS_GLOBAL_DAY=2000000`（单次完整解卦约 2~7 万 token，这个值约合几十次；按实际解卦频次调，不是代码下限），并在 `B2` 第 4 条手工验证一次熔断。
7. **HTTP 状态码按语义分开**：`/api.php` 与 `/tools.php` 的**参数非法**（`coins` 不是 6 个 6/7/8/9、`coins` 不是数组、缺 `tool`、坏 JSON）回 400 + 安全错误码（`INVALID_COINS` / `MISSING_TOOL` / `BAD_JSON`），不再回 500 让人以为服务端挂了，也不再“静默改成随机起卦”掩盖调用方错误；**服务端异常**仍是 500 `SERVER_ERROR`（知识库缺失在 `/tools.php?action=stats` 回 503 `KB_NOT_BUILT`），详情只进日志。工具层的**语义失败**（`NO_CHART` / `REFERENCE_FORBIDDEN` 等）保持 200 信封，因为模型要据此纠下一步。前端只按 `res.ok` 与 `error`/`message` 处理，两种状态都不影响现有交互。
8. **引文额度是 per-session，不是 per-IP，会话可以重签**：`LIUYAO_MAX_KB_CHARS_PER_SESSION`（默认 40000）与 `LIUYAO_MAX_KB_READS_PER_SESSION`（默认 40）只约束**一个会话**。`GET /api.php?action=session` 每签发一个新会话，额度就从 0 重算；签发限额默认 `LIUYAO_MAX_MINT_PER_HOUR_IP=30`，所以同一个 IP 一小时的实际上限约 `30 × 40000 = 120 万字`——足够在约 1.5 小时内搬走全库（正文约 180 万字）。
   **因此**：“封顶 2%”只在**单会话**意义下成立。要真正按人封顶，需要再加一个 `LIUYAO_MAX_KB_CHARS_PER_IP_DAY` 维度（与 token 日预算同款，默认 0 = 不限），或把 `LIUYAO_MAX_MINT_PER_HOUR_IP` 调小。这两条都还没做，属于已知残余风险，不是已修复。
   **另**：`lookup_rule` 返回的规则正文（`skills/liuyao/*.md`，合计约 8 千字）**不计**这两个额度——它和 180 万字的参考书不同源，且 20 次调用能枚举出的上限只有约 6.7 千字，不构成同类导出面。
   **已知行为（不是 bug）**：字符额度不够覆盖某次 `read_reference` 时，这一次展开会先扣掉一次次数、再被拒，而且这次**不会退**——更准确地说，只要额度还没被"用满"（`used < max`），每一次被拒的 read 都会继续扣，直到次数上限或者字符额度被别的调用填满。要退就得允许"被拒不计次"，那等于给了一个反复试探不花额度的口子；要挪到取到正文之后再扣，闸就从前置变成后置、并发下能多拿一笔。两害相权保留白扣。
9. **首页的两条头本仓库修不了：点击劫持与首跳降级仍是敞口**。首页 HTML 由宿主机的前置 nginx 直接返回，`.htaccess` 和 PHP 的 `header()` 都够不到；meta 形式又不支持 `frame-ancestors`，`Strict-Transport-Security` 更没有 meta 形式。所以：
   - 已经做到的：首页 meta CSP（`script-src 'self'`，能挡住宿主机注入的 `<script>`；注入的广告 `<a>`/`<div>` 由 `/host-cleanup.js` 删）；
   - **仍然敞着**：任意站点可以 iframe 嵌入本站（点击劫持），`http://` 首跳可被中间人降级；
   - 要关闭必须在前置代理加 `X-Frame-Options` + `HSTS` + `frame-ancestors`，模板在 `deploy/nginx-security-headers.conf`。**主机不给改 nginx 就是做不到**，这条应当作为"已知敞口"记录在案，而不是在安全检查里打勾。
10. **真实客户端 IP 代码侧已收口，但主机侧还得自己配**：所有"按 IP"的键（签发、请求、工具、令牌的 IP 绑定）现在都走 `src/Security/ClientIp.php`：只有 `REMOTE_ADDR` 落在 `LIUYAO_TRUSTED_PROXIES`（默认 `127.0.0.1,::1`）里才采用代理给的头，`X-Forwarded-For` 从右往左取第一个不可信的跳，非法值一律退回 `REMOTE_ADDR`；两个头都有却指向不同 IP 时两个都不用、退成 `source=conflict`。
    **代码只能"用对头"，不能"让头出现"**，而这事的失败模式有四种，后果差别很大：
    - **代理不传任何头**：`REMOTE_ADDR` 是回环，所有按 IP 的限额塌缩成一个**全站单桶**（#46 描述的场景），`source=remote`；
    - **只覆盖 `X-Real-IP`**：没人伪造时 `ip` 是对的；但任何访客发一个**不可信且矛盾**的 `X-Forwarded-For: 9.9.9.9` 就能逼出 `conflict` → 全站退化成单桶；
    - **只覆盖 `X-Forwarded-For`**：伪造的 `X-Real-IP` 与 XFF 右端对不上 → `conflict` → 单桶（这一种是"一伪造就坏"，不伪造也正常）；
    - **两个头都没覆盖（最容易犯）**：nginx 默认把客户端自带的请求头原样透传给上游，于是客户端自己写的那个头被采信——**每个访客都能自选 IP**，按 IP 限额与 IP 绑定同时被绕过。这种情况不可观测（攻击者拿到的是一个看起来完全合法、由他自己挑的 IP）。
    **注意互校的前提**：两个头互相校验只在"至少覆盖了一个头"时才成立。一行 `proxy_set_header` 都不写时，两个头都是客户端透传的，客户端只发一个就会被采信，互校根本不触发——所以别把"有互校"当成"可以不配"。
    **只写一行和一行都不写是两种方向不同的事故**：前者是"可被单个 IP 打瘫"（他能把请求桶 `60/小时` 或工具桶 `60/分钟` 吃光，自己也被关在同一个桶里），后者是"完全绕过"（谁都能自选 IP，可以无限用）。不排序，直接照模板写两行：`proxy_set_header X-Real-IP $remote_addr;` + `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`，写在转发到 Apache 的那个 `location` 里。
    **中间还有一跳代理时**，`$remote_addr` 是那一跳的地址而不是客户端，内层只能**转发**外层写好的值（`proxy_set_header X-Real-IP $http_x_real_ip;`），并把中间跳地址加进 `LIUYAO_TRUSTED_PROXIES`。每层都写 `$remote_addr` 时，两个头会变成同一个中间跳地址：该地址在可信列表里 → `conflict`（同机两级就是这种）；不在里面 → **不报错**，只是所有人塌缩成"中间跳"一个桶（`source=real_ip`）。详见 `deploy/DEPLOY.md` 7.1。
    **怎么确认配好了**：`GET /tools.php?action=ip`（要带令牌），**先看 `ip`**——不像内网/回环的公网地址在单跳代理下就算通；`ip` 仍是 `127.0.0.1` 且 `remote_trusted=true` 说明代理没传头；`source=conflict` 说明两个头对不上（已退回 `REMOTE_ADDR`，不放行但没区分度，应纳入监控）；`remote_trusted=false` 说明信任列表没把代理地址算进去（含 `REMOTE_ADDR` 呈成 `::ffff:127.0.0.1` 的双栈形态）。有中间跳代理时"看 ip 是不是公网"会误判，**可靠做法是拿两种出口对比**（手机热点 vs 家宽，两次 `ip` 必须不同且各等于自己的真实出口）。`source` 共五种取值，含义见 `deploy/DEPLOY.md` 7.1。
    **不要为了"让它动"就把 `LIUYAO_TRUSTED_PROXIES` 设成 `0.0.0.0/0`**：那等于相信任何客户端自己写的 `X-Real-IP`，洞与"两个头都没覆盖"是同一个（`X-Real-IP` 单值即采信），只是细节不完全等价——把整条 XFF 链都当可信会让伪造 XFF 失效，伪造 `X-Real-IP` 仍然生效。总之比单桶糟得多。
    **线上实测（2026-12-03）多了一种更坏的形态**：宿主在 PHP 之前把客户端自带的 `X-Forwarded-For` 写进了 `REMOTE_ADDR`。`GET /tools.php?action=ip` 带 `X-Forwarded-For: 5.6.7.8` 返回 `{"ip":"5.6.7.8","source":"remote","remote":"5.6.7.8","remote_trusted":false}`；轮换 XFF 可连续签发多个令牌。此时代码里的"`REMOTE_ADDR` 是不可伪造锚点"前提不成立，按 IP 的限额、令牌绑定、session 预算全部可绕过。**验证方式必须是伪造头测试**：带 `X-Forwarded-For: 5.6.7.8` 请求 `action=ip`，`ip` 必须不变；只看"`ip` 是公网地址"会把这种形态判成正常。根治只能在主机/前置代理层剥离并覆盖客户端 XFF。
11. **响应完整性不受本仓库控制：宿主机在每份响应尾部注入第三方 HTML/JS**（#40）。表现是 `/api.php` 的 `Content-Type` 仍是 `application/json`，正文末尾却多出几十到几百字节（实测连宿主机 WAF 自己的 JS 挑战脚本也会被塞进 JSON 尾部），标准 `JSON.parse` 直接失败；HTML 里被注入的 `<script>` 则在**站点 origin 内执行**。注入出现在我们的响应**离开之后**，所以 CSP、安全响应头、服务器端"收尾校验再输出"**都管不到它**——这是宿主行为，不是配置问题。
    **能做的两件事已经做了**：`parseJsonLoose` 保留兜底但**不再静默**（尾部有多余字节就 `console.warn` 并指向迁移文档）；`tools/response-integrity.php` 给出可重复判据（看尾部 + 正文特征 + `</body>`/`</html>` 之间，而不是"能不能解析"，退出码 `0` 干净 / `1` 注入 / `2` 没验到）。注意 **`2` 不代表干净**：这台主机常把请求挡到一张 **200** 返回的 JS 挑战页，脚本会标成 `[SKIP]`。
    **注入不一定在尾部**：线上实测广告横幅在 `</body>` 与 `</html>` 之间，只查 `</html>` 之后会假绿；检查器已补正文特征与 `between` 判据。
    **根治只有换主机**，并按 `deploy/HOST-MIGRATION.md` 第 3 节逐项验收（完整性 / 静态资源与缓存 / 安全响应头 / 运行环境 / 旧入口）。验收的硬指标是"`/` 的 `</body>` 与 `</html>` 之间只有空白、`</html>` 之后 **0 字节**、正文无 `host.coms.su` 等特征；`/api.php` 的尾部是 `}` 且**严格** `JSON.parse` 通过"，不是"差不多干净"。
12. **首页 HTML 长缓存 + WAF 挑战的组合：Cookie 过期后的第一次操作会失败一次，刷新即恢复**（2026-12-03 实测，issue #63 已按站点定位关闭）：`GET /` 返回 `Cache-Control: max-age=2592000, public`（30 天），`__test` Cookie 由挑战页的 JS 种下。Cookie 过期后 `/api.php` 返回 **200 text/html** 的 `/aes.js` 挑战页（实测响应头里**没有** `Set-Cookie`），XHR 不执行 JS，所以这一次排盘会失败；**文档级刷新**会让挑战页重新执行并补上 Cookie，之后正常。
    **本机定位下接受**：纯浏览器小站，不做非浏览器调用方、不做探活，刷新一次的代价可接受。**换主机时仍按硬指标验收**：`index.html` 用 `no-cache` 或 `max-age=0, must-revalidate`（`/assets/*` 带 hash 可长缓存），JSON 接口关掉 JS challenge 或加白名单；验收方式是清 Cookie 后 `POST /api.php` 必须拿到 `application/json`。
13. **配额计数现在落在一个 SQLite 库里，位置仍然是"Web 根之外"这条硬规矩**（#70）：所有计数/预算/并发槽位统一写 `$LIUYAO_SEC_DIR/quota/quota.sqlite`（另带 SQLite 自己的 `-journal`/`-wal` 临时文件与 `quota.sqlite.init.lock`）。原来是一个键一个 `*.json`（`ip-<sha256>`、`tool-ip-*`、`slots-*`、`global`、`budget.lock`），迁库只是换存储介质，载荷结构没变。
    **必须做到的**：这个库和会话、密钥同级别，**不能放在站点根目录里**（`LIUYAO_SEC_DIR` 指向 Web 根会被 `Storage::dataDir()` 直接拒绝启动）。数据库文件比 JSON 更"值钱"：里面是全部按 IP 的计数与限额状态，泄露它等于把限流阈值和活跃 IP 一起交出去——虽然 IP 已哈希，但配合时间窗口仍可对照。
    **回退方式**：`LIUYAO_QUOTA_BACKEND=file` 立刻退回原来的 `*.json` 实现，不改代码、不需要重启顺序；`auto`（默认）在缺 `pdo_sqlite` 或目录不可写时也会自动退回并写一条 `error_log('liuyao: 配额存储降级为 JSON 文件：…')`，上线后 grep 这一行即可确认实际跑的是哪套。显式 `=sqlite` 打不开库会直接抛异常（不静默降级），宁可启动失败。
    **迁移不需要导数据**：计数全是滚动窗口（小时/分钟/自然日/TTL 槽位），冷启动从 0 开始是正常状态，最多放行一小段时间的额度；`data/quota/*.json` 可以原样留着不管，也可以删。
14. **解卦并发：全站 3 个槽位，按 IP 再限 1 个，满了排队而不是直接失败**（#67）：`/llm.php` 的槽位名原来写死成 `llm-ip`，所有访客共用一个文件，"每 IP 并发 1"实际是"全站并发 1"；现在按 `llm-ip-<sha256(ip)>` 分桶，`llm_conc_global`（默认 3）才真正起作用。
    **排队在客户端做**：全站满时返回 `429 SERVER_BUSY` + `Retry-After`（`LIUYAO_LLM_QUEUE_RETRY`，默认 5 秒），前端按这个间隔轮询重试（带 ≤1 秒抖动），最多等 5 分钟；同 IP 已有解卦在进行时返回 `429 CONCURRENCY_LIMITED`（不排队，因为排队的还是同一个人）。
    **槽位检查必须排在请求次数配额之前**：排队靠反复重试实现，每次重试都会打到 `/llm.php`；如果先扣会话配额（40）与每 IP 小时配额（60），一次 5 分钟的排队就能把两者耗光，用户会在排队中途收到 `QUOTA_EXCEEDED`。所以顺序是 认证 → 槽位 → 请求配额 → 请求体校验 → 预算。
    **为什么不服务端排队**：让 PHP 进程在 `sleep` 里等槽位同样占着 worker，那正是 #41 要治的问题。服务端只负责给出"多久再来"，等待的成本放在浏览器；响应文案因此只说"稍候重试"，不承诺服务端已代为排队。
    注意这条与 #62 联动：IP 可伪造就意味着"每 IP 1 个"可被绕开，真正兜底的仍是全站 3 个槽位与全局日 token 预算。
15. **访问口令：进站输一次，只解锁「解卦」，排盘照旧**（#71）：配置里出现 `access_passwords`（标签 => `password_hash`）时门自动打开，未配则完全不拦——升级不会把站锁住。
    **口令只在校验那一次出现在请求里**：`POST /api.php?action=unlock` 换回一张 HMAC 票据（`v1.<payload>.<sig>`，默认 30 天，`LIUYAO_UNLOCK_TTL` 可调），之后每次 `/llm.php` 带 `X-Liuyao-Unlock`。票据**不进 Cookie**：Cookie 会被任意同源请求自动带上，等于给 CSRF 留门；header 只有站内代码会加。前端按站长要求存 `localStorage`。
    **票据签名域与会话令牌分开**（`unlock.v1.` 前缀），两类票不能互相顶替；票据里的标签必须在当前配置里仍然存在，所以**删掉某个标签 = 立刻吊销它签出的全部票据**，这是换口令之外唯一的"下线某个设备"的手段。
    **失败处理是严格锁定**：同一 IP 5 次错口令锁 1 小时（锁定期内正确口令也拒绝），每次失败固定延时 250ms。**不做全站计数锁定**——`X-Forwarded-For` 可伪造（见第 10 条），全站计数器会被一个人刷满、把站长自己永久锁在门外，那是 DoS 而不是防护。代价是换 IP 就能接着试，所以**口令本身必须够长**：`tools/hash-password.php` 强制 ≥12 位、用 bcrypt cost=12，并拒绝生成明文条目（`AccessGate` 也会把非哈希值过滤掉，写错了不会以为生效）。
    **没解锁时 `/llm.php` 回 `403 LOCKED`**，前端据此弹口令框；`/api.php` 排盘与 `/tools.php` 不受影响（"只能基础排盘"就是字面意思）。`/llm.php?action=health` 多返回 `gate` / `unlocked`，前端靠它决定要不要弹框——没配口令的部署不会莫名被拦。
