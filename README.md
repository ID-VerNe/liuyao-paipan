# 六爻排盘

在线起卦工具，支持纳甲、世应、六亲、六神、伏神、月卦身、反吟伏吟、日建长生、变爻/空破、三合局。

> 6/7/8/9 采用通行定义：6 老阴、7 少阳、8 少阴、9 老阳。旧历史盘如按旧版反转语义生成，请重新起卦。

> **在线体验**: [https://liuyao.likesyou.org/](https://liuyao.likesyou.org/)

---

## 功能

### 核心排盘
- 三枚硬币起卦（老阳/老阴/少阳/少阴）
- 纳甲（按上下卦分配地支）
- 世应定位（八宫卦序）
- 六亲推算（宫位五行 vs 爻五行）
- 六神分配（日起青龙）
- 五行方位

### 增强功能
| 功能 | 说明 |
|------|------|
| 日建长生 | 每爻五行对日支的十二宫状态，仅作辅助；断卦旺衰看月建/日辰 |
| 变爻 / 空破 | 动爻变出地支、化进/化退，旬空、月破、日冲 |
| 月卦身 | 阳世从子起、阴世从午起 |
| 伏神 | 缺失六亲从本宫首卦查找 |
| 反吟伏吟 | 卦反吟、爻反吟（地支相冲）、伏吟检测 |
| 三合局 | 申子辰水局、亥卯未木局、寅午戌火局、巳酉丑金局 |

## 项目结构

```
src/
├── Application/
│   ├── LiuYaoService.php              # 编排器
│   └── Service/
│       ├── GuaConversionService.php    # 卦象转换
│       ├── NajiaService.php            # 纳甲
│       ├── WuxingService.php           # 五行、十二长生、三合局
│       ├── LiuqinService.php           # 六亲
│       ├── ShiYingService.php          # 世应
│       ├── SixAnimalService.php        # 六神
│       ├── TimeInfoService.php         # 时间干支、旬空
│       ├── FushenService.php           # 伏神
│       ├── GuaShenService.php          # 月卦身
│       └── FanFuYinService.php         # 反吟伏吟
├── Agent/                              # AI 解卦工具层
│   ├── ChartTool.php                   # 排盘序列化
│   ├── ChartFacts.php                  # 事实层
│   ├── RuleBook.php                    # 规则按需加载
│   ├── KnowledgeBase.php               # 参考书 BM25
│   ├── DraftAudit.php                  # 确定性复核
│   ├── ToolService.php                 # ToolCore
│   └── LlmProxy.php                    # 服务端 LLM 代理
├── Domain/
│   ├── Constants.php                   # 兼容层
│   ├── Constants/
│   │   ├── GuaConst.php                # 卦象、纳甲、八宫卦序
│   │   ├── WuxingConst.php             # 五行、六亲、十二长生、三合局
│   │   └── LiuyaoConst.php             # 爻类型、旬空、六神、卦身
│   └── Models/
│       ├── Yao.php
│       ├── Gua.php
│       └── LiuyaoResult.php
└── Utils/LunarCalendar/                # 农历计算（干支、节气、朔闰）
```

## 验证

| 套件 | 测试数 | 覆盖内容 |
|------|--------|----------|
| 单元测试 | 83 | 爻变、纳甲、世应、旬空、五行、六亲、六神、日建长生、月卦身、伏神、反吟、三合局（日辰/月建引动）、年柱 |
| 64卦全覆盖 | 728 | 卦名、宫位、五行、纳甲384爻、世应、4八纯卦六亲 |
| 经典案例对照 | 83 | 乾为天、坤为地、水火既济、天地否、风泽中孚（增删卜易/卜筮正宗） |
| #33 回归 | 22 | 7/8 阴阳、变爻/空破、旧盘字段兼容、飞破伏出、动爻冲世、即时饮食应期、[S#] 清洗 |

## 运行要求

- PHP 8.1+
- `mbstring`、`curl`、`openssl`、`json` 扩展
- 前端需要 Node.js / pnpm（仅开发与构建时需要）

## 快速开始

```bash
git clone https://github.com/ID-VerNe/liuyao-paipan.git
cd liuyao-paipan
php -S 127.0.0.1:8080
```

前端开发模式（Vite 会把 `/api.php`、`/tools.php`、`/llm.php` 代理到 8080）：

```bash
cd liuyao-frontend
pnpm install
pnpm dev
```

## AI 解卦 Agent

排盘结果下方新增「AI 解卦」面板。它不再是“一次请求塞满事实 + 预计算六步 + 单轮生成”，而是 **Pi-style 单 Agent 渐进式工具循环**：

```text
用户问题
  ↓
浏览器 AgentLoop（一个 messages + 一个 while 循环）
  ↓
LLM 决定下一步
  ├─ 调工具 → 拿 observation → 回到 LLM
  └─ 调 save_draft / audit_draft / submit_report → 成稿
```

- 一个 Agent，没有 Orchestrator、阶段 Agent 或 handoff；
- 初始上下文只有小系统提示 + 用户问题 + 工具 schema；
- 排盘、事实、规则、参考书都由工具按需加载，模型看到结果后再决定补查什么；
- 确定性计算和硬校验留在 PHP：`cast_chart`、`get_facts`、`audit_draft`、`submit_report`；
- 浏览器本地维护 `case`（chart/facts/evidence/draft），PHP 工具层无状态；
- API Key 只在服务端 `agent-config.local.php`，浏览器不接触。

### 工具

`POST /tools.php`，Body `{tool, args, case}`，返回 `{ok, summary, data, refs, next, warnings}`。

状态码按“谁的错”分：请求本身不合法（坏 JSON、缺 `tool`、`cast_chart` 的爻值不是 6 个 6/7/8/9）回 **400** + 安全错误码（`BAD_JSON` / `MISSING_TOOL` / `INVALID_COINS`）；工具内部的语义失败（`NO_CHART`、`REFERENCE_FORBIDDEN`、`BAD_SECTION` 等）仍回 **200 信封**（`ok:false` + `error` + `retryable` + `suggested`），因为模型要据此决定下一步调什么；未登记的异常回 **500** `SERVER_ERROR`（`/tools.php?action=stats` 读不到知识库时回 **503** `KB_NOT_BUILT`；工具调用内部的 `KB_NOT_BUILT` 仍走 200 信封），详情只进服务端日志。`/api.php` 同理：`coins` 省略、`"random"` 或空数组表示随机起卦，给了但格式/取值不对回 400 `INVALID_COINS`，不再静默改成随机。

`/api.php` 是唯一免令牌的写入口，限额也在这里：每 IP 每分钟 `LIUYAO_MAX_API_REQ_PER_MIN_IP`（默认 120）次，超限回 429 `RATE_LIMITED` + `Retry-After: 60`。排盘与令牌签发各用一个桶（签发不会被排盘挤掉），两桶同一额度；新建会话另受 `LIUYAO_MAX_MINT_PER_HOUR_IP` 约束，那一层的 429 不带 `Retry-After`。`POST` 请求体上限 `LIUYAO_MAX_API_PAYLOAD_BYTES`（默认 8KB），超限回 413 `PAYLOAD_TOO_LARGE`；只接受 `application/json`，其余回 415 `UNSUPPORTED_MEDIA_TYPE`。默认值是按“正常起卦一次几百字节、一分钟撑死几十次”定的；`0` 只对**每分钟请求数**表示不限，请求体上限没有“不限”档（设 0 会按 1 字节处理）。

`POST /tools.php` 与 `GET /tools.php?action=stats` 都需要 `X-Liuyao-Token`（`GET /api.php?action=session` 签发）。`read_reference` 只能展开本会话 `search_references` 检索到过的片段，其余返回 `REFERENCE_FORBIDDEN`；`stats` 只回 `chunks/terms/books` 三个计数，`?action=ip` 只回 `ip/source/remote/remote_trusted`（运维自检代理有没有把真实 IP 传下来，见 `deploy/DEPLOY.md` 7.1）。工具失败分两类：已登记的“可公开异常”（`NO_CHART`、`INVALID_COINS`、`KB_NOT_BUILT`、`BAD_SECTION`、`BAD_REFERENCE`、`REFERENCE_FORBIDDEN`、`REFERENCE_NOT_FOUND`、`REFERENCE_BUDGET`）会带安全文案、`retryable` 和 `suggested`，模型可据此纠正；未登记的异常统一 `TOOL_FAILED` + 通用文案，细节只进服务端日志。限额：`LIUYAO_MAX_TOOL_CALLS_PER_SESSION`（默认 240）、`LIUYAO_MAX_TOOL_REQ_PER_MIN_IP`（默认 60）、`LIUYAO_MAX_TOOL_PAYLOAD_BYTES`（默认 2MB）。

知识库取证另有两个**按会话**的额度，治的是“按词遍历整本参考书”这种批量导出：`LIUYAO_MAX_KB_CHARS_PER_SESSION`（默认 40000 字符）、`LIUYAO_MAX_KB_READS_PER_SESSION`（默认 40 次原文展开）。字符额度用尽后 `search_references` 仍返回命中清单（`id`/`book`/`section`/`score`）但不再带正文、也不再登记可展开的 ref，`read_reference` 直接回 `REFERENCE_BUDGET`；超额的那一笔**一分都不记**，不是“先给再截断”。两项设 `0` 表示该维度不限。`search_references` 的显式 `terms` 只认词表内的术语，一次最多 3 个，被丢弃的词进 `warnings`。

注意这两个额度是**按会话**算的：`GET /api.php?action=session` 重签一个新会话，额度就从 0 开始，而签发限额默认 30 次/小时/IP，等于同一 IP 一小时内约可拿到 120 万字（全库正文约 180 万字）。要按人封顶得再加一层 per-IP 日额度，见 `deploy/SECURITY-CHECKLIST.md` 的残余风险第 8 条。

| 工具 | 作用 |
|---|---|
| `classify_question` | 参考分类、时间范围、自占/代占；最终类别由 Agent 判断 |
| `get_current_time` | 查询服务器当前时间、起卦时间与流日干支 |
| `resolve_date` | 把“明天/12月3日/2026-12-03/下周三”等换算为公历日期与流日干支 |
| `cast_chart` / `inspect_chart` | 起卦 / 查看六爻、世应、纳甲、变卦 |
| `resolve_yongshen` | 按类别取用神，返回主用神与候选 |
| `get_facts` | 旺衰、动变、特殊结构、指定日期/应期，可按 section 拉取；`yingqi` 可带 `hours` |
| `lookup_rule` | 从 `SKILL.md` / `ruleset.md` / `yongshen.md` 按 topic 取规则段 |
| `search_references` | BM25 检索参考书，最多 3 条，返回 `[S#]` |
| `read_reference` | 展开某条片段上下文 |
| `audit_draft` | 确定性复核结构、引用、日期、用神、动爻、绝对化措辞 |
| `submit_report` | 最终硬校验并提交 Markdown |

前端本地工具还有 `save_draft`（写稿）与 `ask_user`（信息不足时暂停）。事项类别不再由页面按钮预选：Agent 读取问题后自行判断，把 `category` 传给 `resolve_yongshen` / `get_facts`；页面只保留可选的求测人性别。

### 目录

| 路径 | 作用 |
|------|------|
| `liuyao-frontend/src/agent/loop.ts` | Pi-style 单循环：LLM → tool_calls → observation → 下一轮 |
| `liuyao-frontend/src/agent/tools.ts` | OpenAI function schema、工具分发、`[S#]` 分配、检索 gate |
| `liuyao-frontend/src/hooks/useAgent.ts` | Agent 状态、trace、audit、暂停/中止 |
| `liuyao-frontend/src/components/organisms/InterpretPanel.tsx` | 真实 tool trace / audit UI |
| `src/Agent/ToolService.php` | 无状态 ToolCore：分类、排盘、用神、事实、规则、检索、audit |
| `src/Agent/DateResolver.php` | 相对/绝对日期与流日干支的统一换算 |
| `src/Agent/ChartTool.php` | 排盘序列化，`api.php` 与 `tools.php` 共用 |
| `src/Agent/ChartFacts.php` | 事实层：只算事实，不写结论 |
| `src/Agent/RuleBook.php` | 规则按 topic 加载 |
| `src/Agent/KnowledgeBase.php` | 参考书分块与 BM25 检索 |
| `src/Agent/DraftAudit.php` | 解卦稿确定性复核 |
| `src/Agent/LlmProxy.php` | 服务端 LLM 代理 |
| `tools.php` / `llm.php` | 工具入口 / LLM 入口 |
| `deploy/` | 虚拟主机部署包与说明 |

### 构建知识库

参考书不入库（`参考书/` 已在 .gitignore），首次运行或换书后需要生成索引：

```bash
node tools/build-kb.mjs
```

输出五个文件（均已在 .gitignore 里）：

| 文件 | 用途 | 大小 |
|---|---|---|
| `kb/chunks.json` | 正文 | ~5.7 MB |
| `kb/index.json` | BM25 倒排 | ~380 KB |
| `kb/manifest.json` | 计数与构建信息 | ~3 KB |
| `kb/meta.json` | 书目表 + 每 chunk 的 book 下标 + 术语表 | ~34 KB |
| `kb/offsets.json` | 每 chunk 在 `chunks.json` 里的字节区间 | ~75 KB |

后两个由 `tools/kb-shard.mjs` 生成（`build-kb.mjs` 末尾会自动调用，也可以单独跑）：

```bash
node tools/kb-shard.mjs         # 重建 kb/ 下的派生文件
node tools/kb-shard.mjs tests/fixtures/kb   # 重建测试用迷你库
```

**为什么拆**：`/tools.php` 每个请求原本都要整读 + `json_decode` 5.7MB，连只回三个计数的 `?action=stats` 也一样（线上实测约 700ms）。拆开后 `stats()` 只读 manifest（约 3 KB，实测读入 2,795 B），检索只读 index + meta 再加最终入选的那几条正文（实测 508,403 B），展开正文按偏移 `fseek` 只取那一条（约 78 KB，其中 75 KB 是一次性的 offsets）。

派生文件缺失、或与 `chunks.json` 对不上（`meta.json` / `offsets.json` 里带 `fingerprint.bytes`，运行期用 `filesize` 比对）时，`KnowledgeBase` 自动回退到"整读 chunks.json"的老路径：**慢，但检索结果与派生路径一致**（`tests/kb_lazy.php` 对两条路径做逐字段对照）。因此代码与产物的上传顺序不受约束。

指纹只比字节数（哈希要把 5.7MB 读一遍，等于把优化吃掉）；万一重建后大小恰好相同而漏过，切片会解不出 JSON，此时按偏移失效处理：记一条 `error_log` 并整读兜底，不会静默返回空结果。

> **升级提醒**：换到这套代码后必须重跑一次 `node tools/build-kb.mjs`（或 `node tools/kb-shard.mjs`）生成 `kb/meta.json` 与 `kb/offsets.json`，否则 `KnowledgeBase` 会一直走整读回退——功能正常，但本页面的优化收益为 0。`deploy/build.ps1` 已经把这两个文件列为打包必需，漏传会在打包阶段失败。

### 模型配置

服务端 OpenAI 兼容配置。`LlmProxy` 与 `LiuyaoAgent` 共用 `src/Agent/ModelSettings.php` 这一套查找链，配置文件按下面顺序找，**第一个存在的文件生效**：

1. 环境变量 `LIUYAO_CONFIG_FILE` 指向的文件
2. Web 根目录的上一级 `agent-config.local.php`
3. Web 根目录内的 `agent-config.local.php`

单个键的取值顺序：环境变量 > 配置文件 > 默认值。

```php
<?php
return [
    'base_url' => 'https://silicon.yuuverne.site/magpie/v1',
    'model' => 'coarena/gpt-6-luna',
    'api_key' => 'sk-...',       // 只放服务端
    'reasoning_effort' => 'max',
    'max_tokens' => 0,           // 0 = 用默认上限 4096；服务端硬上限 8192
    'temperature' => 0.3,        // 可选
    'ca_bundle' => '/path/to/cacert.pem', // 可选，缺省用 certs/cacert.pem
];
```

`/llm.php` 的 `max_tokens`、`model`、`temperature` 由服务端决定，客户端传值会被忽略；接口只支持非流式（`stream:true` 返回 400），输出上限可用 `LIUYAO_MAX_OUTPUT_TOKENS` 调整（默认 4096，硬顶 8192）。`POST /llm.php` 与 `/tools.php` 都需要 `X-Liuyao-Token`（`GET /api.php?action=session` 签发）。

环境变量：`LIUYAO_LLM_BASE`、`LIUYAO_LLM_MODEL`、`LIUYAO_LLM_KEY`、`LIUYAO_LLM_REASONING`、`LIUYAO_CONFIG_FILE`、`LIUYAO_CA_BUNDLE`。

### 会话与配额（`src/Security`）

- `LIUYAO_SESSION_SECRET`：会话令牌签名密钥，至少 32 个字符；不设置时自动生成到下方安全数据目录，只生成一次。
- `LIUYAO_SEC_DIR`：会话、配额与密钥文件的存放目录，**必须在 Web 根目录之外**（默认 `sys_get_temp_dir()/liuyao-sec`，若指向 Web 根内会直接报错）。Web 根判定依赖 `$_SERVER['DOCUMENT_ROOT']`；CLI 下该值不存在时不做此项校验，部署时请确保目录本身在站点根之外。共享主机上 `/tmp` 往往是同机多账户共享的，默认值等于把 `session-secret.key` 和会话文件放在"同机可见"的位置——目录以 `0700`、文件以 `0600` 创建，所以风险不是"被读到"，而是别的账户预创建同名目录/软链抢占，以及 `/tmp` 清理器删掉密钥导致全员会话失效。**线上必须显式设成私有目录**（如 `/home/USER/liuyao-sec`，权限 0700）。
- 日 token 预算（`LIUYAO_MAX_TOKENS_PER_IP_DAY` / `LIUYAO_MAX_TOKENS_GLOBAL_DAY`）走“预留 → 上游 → 结算”：`/llm.php` 在调上游前用 `reserveBudget()` 原子地把预计消耗计入 IP 与全局计数器（同一把锁，避免并发一起放行），上游失败会全额退回，实际 usage 高于/低于预留按差额补退。**默认 `0` 表示不限，也就是本地默认没有日消费上限**——这是为了不打断正常使用而刻意保留的默认，key 一旦被盗用必须靠**网关侧日预算**兜底（见 `deploy/SECURITY-CHECKLIST.md` C 段）。要开本地这层，设成非 0 值（起始参考 `2000000`，单次完整解卦约 2~7 万 token，约合几十次）。
- **并发槽位**（`LIUYAO_MAX_LLM_CONCURRENCY_IP` 默认 1、`LIUYAO_MAX_LLM_CONCURRENCY_GLOBAL` 默认 3、`LIUYAO_LLM_SLOT_TTL` 默认 300 秒）：限的是"**同时**在跑几个上游请求"，不是"一分钟几次"。只限次数挡不住长请求——`set_time_limit(240)` 下一个请求就占住一个 PHP worker，十来个并发就能把 php-fpm 池吃光，连 `/api.php` 排盘都会跟着无响应。抢不到回 429（`CONCURRENCY_LIMITED` / `SERVER_BUSY`）+ `Retry-After: 5`。槽位在 `finally` 与 `register_shutdown_function` 两侧释放（`exit` 不执行 `finally`），并按 TTL 回收——进程被硬切时不会永久少一个槽位。`0` 表示该维度不限。
- 多机部署时各机器独立计数与密钥；当前部署形态是单虚拟主机。
- `LIUYAO_TRUSTED_PROXIES`：可信反向代理地址，逗号分隔的 IP 或 CIDR，默认 `127.0.0.1,::1`（只信回环）；设成空串表示谁都不信。所有"按 IP"的键（限额、令牌 IP 绑定）都由 `ClientIp` 决定：只有 `REMOTE_ADDR` 命中可信列表才看代理头，`X-Forwarded-For` 从右往左取第一个不可信的跳，非法值退回 `REMOTE_ADDR`；两个头都有却指向不同 IP 时两个都不信、退回 `REMOTE_ADDR` 并标 `source=conflict`（说明有一层代理漏覆盖了它该覆盖的头）。**不配代理头的两种失败后果不同**：代理不传头 → 全站单桶；两个头都没覆盖 → 客户端自写的值被直接采信，每个访客能自选 IP（更糟，且不可观测）。互校只在"至少覆盖了一个头"时才起作用，所以那两行 `proxy_set_header` 都别省；只写一行和一行都不写是两种方向不同的事故——前者可被单个 IP 用伪造头打进同一个桶，后者是完全绕过（谁都能自选 IP）。配法与自检（`GET /tools.php?action=ip`）见 `deploy/DEPLOY.md` 7.1。


### 本地开发

```bash
php -S 127.0.0.1:8080
cd liuyao-frontend && pnpm dev
```

Vite 已代理 `/api.php`、`/tools.php`、`/llm.php` 到 `127.0.0.1:8080`。

### 部署

不再使用 Cloudflare Worker。前端由 Vite 构建成静态文件，与 PHP 入口一起同源托管在现有虚拟主机：

```powershell
cd liuyao-frontend && pnpm build
cd ..
pwsh -File deploy/build.ps1
```

产物是 `deploy/public_html/` 与 `deploy/liuyao-agent-public_html.zip`。上传、Key 放置、`.htaccess`、WAF 与冒烟测试详见 [`deploy/DEPLOY.md`](deploy/DEPLOY.md)；上线前/后的逐项核对见 [`deploy/SECURITY-CHECKLIST.md`](deploy/SECURITY-CHECKLIST.md)，线上复测可直接跑 `pwsh -File tools/retest-security.ps1 -BaseUrl https://你的域名`。

打包**不包含任何密钥**：包内只有 `agent-config.example.php`。上传后把 key 配到站点根目录之外（`LIUYAO_CONFIG_FILE` 或根目录上一级），`build.ps1` 结束前会跑 `tools/verify-package.ps1`，包里有配置文件或疑似密钥就直接失败。

提交前/发布前的密钥自检：

```powershell
pwsh -File tools/scan-secrets.ps1                 # 扫仓库里被 git 跟踪的文件
pwsh -File tools/scan-secrets.ps1 -Path deploy/public_html
pwsh -File tests/security_package.ps1             # 部署包与扫描器的自动化测试
```

## 测试

```powershell
php tests/test_cases.php
php tests/verify_64gua.php
php tests/verify_classic_cases.php
php tests/security_core.php
php tests/security_budget.php
php tests/security_agent_config.php
pwsh -File tests/security_llm_e2e.ps1
pwsh -File tests/security_tools_e2e.ps1
pwsh -File tests/security_package.ps1
pwsh -File tests/security_headers_e2e.ps1
pwsh -File tests/security_scan.ps1
```

## License

MIT