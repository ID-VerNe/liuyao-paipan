#requires -Version 7.0
<#
  /tools.php 认证 + 限流 + read_reference 会话内引用 端到端测试。

  - 仓库里没有 kb/（要 node tools/build-kb.mjs 才能生成），所以这里把
    tests/fixtures/kb 的迷你知识库复制进临时站点根，保证测试可离线跑；
  - 起多个 php -S 实例，每个用独立 LIUYAO_SEC_DIR 与不同限额；
  - 全程不触网、不读 agent-config.local.php。

  用法：pwsh -File tests/security_tools_e2e.ps1
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'

$tmp = Join-Path $env:TEMP ('liuyao-tools-e2e-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $tmp | Out-Null

Get-ChildItem -Path $env:TEMP -Directory -Filter 'liuyao-tools-e2e-*' -ErrorAction SilentlyContinue |
    Where-Object { $_.LastWriteTime -lt (Get-Date).AddHours(-1) } |
    Remove-Item -Recurse -Force -ErrorAction SilentlyContinue

$failures = 0
$procs = [System.Collections.Generic.List[object]]::new()

function Check([string]$name, [bool]$cond) {
    if ($cond) {
        Write-Output "  [PASS] $name"
        return
    }
    $script:failures += 1
    Write-Output "  [FAIL] $name"
}

function NewSite([string]$dir, [bool]$withKb) {
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    foreach ($f in @('tools.php', 'api.php', 'autoloader.php')) {
        Copy-Item -LiteralPath (Join-Path $Root $f) -Destination $dir
    }
    foreach ($d in @('src', 'data')) {
        Copy-Item -LiteralPath (Join-Path $Root $d) -Destination $dir -Recurse -Force
    }
    if ($withKb) {
        $kb = Join-Path $dir 'kb'
        New-Item -ItemType Directory -Force -Path $kb | Out-Null
        Copy-Item -Path (Join-Path $PSScriptRoot 'fixtures\kb\*') -Destination $kb
    }
}

function StartApp([int]$port, [string]$siteDir, [hashtable]$limits) {
    $env:LIUYAO_SEC_DIR = Join-Path $tmp "sec-$port"
    $env:LIUYAO_SESSION_SECRET = 'e2e-tools-secret-0123456789abcdef01234567'
    Remove-Item Env:LIUYAO_MAX_TOOL_REQ_PER_MIN_IP -ErrorAction SilentlyContinue
    Remove-Item Env:LIUYAO_MAX_TOOL_CALLS_PER_SESSION -ErrorAction SilentlyContinue
    Remove-Item Env:LIUYAO_MAX_TOOL_PAYLOAD_BYTES -ErrorAction SilentlyContinue
    Remove-Item Env:LIUYAO_MAX_KB_CHARS_PER_SESSION -ErrorAction SilentlyContinue
    Remove-Item Env:LIUYAO_MAX_KB_READS_PER_SESSION -ErrorAction SilentlyContinue
    # 不显式清掉，上一个站点的信任列表会漏到下一个站点，IP 断言就测串了
    Remove-Item Env:LIUYAO_TRUSTED_PROXIES -ErrorAction SilentlyContinue
    foreach ($key in $limits.Keys) {
        Set-Item -Path "env:$key" -Value ([string]$limits[$key])
    }
    $p = Start-Process -FilePath 'php' `
        -ArgumentList @('-S', "127.0.0.1:$port", '-t', $siteDir) `
        -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput (Join-Path $tmp "app-$port.out") `
        -RedirectStandardError (Join-Path $tmp "app-$port.err")
    $script:procs.Add($p) | Out-Null
}

function WaitReady([string]$base) {
    for ($i = 0; $i -lt 40; $i++) {
        try {
            $r = Invoke-WebRequest -Uri "$base/api.php?action=session" -SkipHttpErrorCheck -TimeoutSec 3
            if ($r.StatusCode -eq 200) { return }
        } catch {
            Start-Sleep -Milliseconds 200
        }
    }
    throw "服务未就绪：$base"
}

function GetToken([string]$base, [hashtable]$extraHeaders = @{}) {
    $r = Invoke-WebRequest -Uri "$base/api.php?action=session" -Headers $extraHeaders -SkipHttpErrorCheck -TimeoutSec 10
    if ($r.StatusCode -ne 200) { throw "session 签发失败：HTTP $($r.StatusCode)" }
    $json = $r.Content | ConvertFrom-Json
    if (-not $json.data.token) { throw 'session 响应缺少 token' }
    return [string]$json.data.token
}

function CallApi([string]$base, [string]$method, [string]$path, [string]$tok, $payload, [hashtable]$extraHeaders = @{}) {
    $headers = @{}
    if ($extraHeaders) { foreach ($k in $extraHeaders.Keys) { $headers[$k] = $extraHeaders[$k] } }
    if ($tok) { $headers['X-Liuyao-Token'] = $tok }
    $params = @{
        Uri                = "$base$path"
        Method             = $method
        Headers            = $headers
        SkipHttpErrorCheck = $true
        TimeoutSec         = 30
    }
    if ($null -ne $payload) {
        $params.Body = if ($payload -is [string]) { $payload } else { ($payload | ConvertTo-Json -Depth 20 -Compress) }
        $params.ContentType = 'application/json'
    }
    $resp = Invoke-WebRequest @params
    $json = $null
    try { $json = $resp.Content | ConvertFrom-Json } catch { }
    [pscustomobject]@{ Code = [int]$resp.StatusCode; Json = $json; Raw = [string]$resp.Content }
}

try {
    $site = Join-Path $tmp 'site'
    NewSite $site $true
    $siteNoKb = Join-Path $tmp 'site-nokb'
    NewSite $siteNoKb $false

    Write-Output '=== 认证与统计（server A：默认限额）==='
    StartApp 18101 $site @{}
    $baseA = 'http://127.0.0.1:18101'
    WaitReady $baseA

    $r = CallApi $baseA 'POST' '/tools.php' '' @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '无令牌 POST -> 401' ($r.Code -eq 401)
    Check '无令牌错误码 UNAUTHORIZED' ([string]$r.Json.error -eq 'UNAUTHORIZED')

    $r = CallApi $baseA 'GET' '/tools.php?action=stats' '' $null
    Check '无令牌 stats -> 401' ($r.Code -eq 401)

    $r = CallApi $baseA 'POST' '/tools.php' 'v1.e30.bogus' @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '伪造令牌 -> 401' ($r.Code -eq 401)
    Check '伪造令牌错误码 BAD_SIGNATURE' ([string]$r.Json.error -eq 'BAD_SIGNATURE')

    $tokA = GetToken $baseA
    $r = CallApi $baseA 'GET' '/tools.php?action=stats' $tokA $null
    Check '合法令牌 stats -> 200' ($r.Code -eq 200)
    $keys = @($r.Json.data.PSObject.Properties.Name)
    Check 'stats 只回 chunks/terms/books' (($keys -join ',') -eq 'chunks,terms,books')
    Check 'stats 不含 php 版本' (-not ($keys -contains 'php') -and $r.Raw -notmatch 'PHP')
    Check 'stats 不含 builtAt' (-not ($keys -contains 'builtAt'))
    Check 'stats books 只回数量' ([int]$r.Json.data.books -eq 2 -and $r.Raw -notmatch '卜筮正宗')
    Check 'stats 片段数正确' ([int]$r.Json.data.chunks -eq 3)

    Write-Output '=== 引用范围（server A）==='
    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'search_references'; args = @{ query = '用神'; limit = 3 } }
    Check 'search_references -> 200' ($r.Code -eq 200)
    $ids = @($r.Json.data.snippets | ForEach-Object { [int]$_.id })
    Check '检索命中片段' ($ids.Count -ge 1 -and $ids -contains 1)

    # 量出"一次检索到底记了多少字"，后面 server F 用它当额度；写死数字会让改 fixture 的
    # 人莫名其妙踩红。CJK 都在 BMP 内，UTF-16 长度与字符数一致。
    $oneSearchChars = 0
    foreach ($s in @($r.Json.data.snippets)) { $oneSearchChars += ([string]$s.text).Length }
    Check '取得单次检索字符数' ($oneSearchChars -gt 0)

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '会话内片段可展开' ($r.Code -eq 200 -and $r.Json.ok -eq $true)
    Check '展开带正文' ([string]$r.Json.data.reference.text -match '用神旺相')

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'read_reference'; args = @{ chunk_id = 2 } }
    Check '未检索过的片段被拒' ($r.Json.ok -eq $false -and [string]$r.Json.error -eq 'REFERENCE_FORBIDDEN')
    Check '被拒时不返回正文' ($null -eq $r.Json.data)

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'read_reference'; args = @{ chunk_id = 999999 } }
    Check '不存在的 id 同样报禁止' ([string]$r.Json.error -eq 'REFERENCE_FORBIDDEN')

    # 换个会话（新令牌）也不继承上一个会话的引用
    $tokA2 = GetToken $baseA
    $r = CallApi $baseA 'POST' '/tools.php' $tokA2 @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '新会话不继承旧会话引用' ([string]$r.Json.error -eq 'REFERENCE_FORBIDDEN')

    $r = CallApi $baseA 'POST' '/tools.php' $tokA '{bad json'
    Check '坏 JSON -> 400' ($r.Code -eq 400)
    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ args = @{} }
    Check '缺 tool -> 400' ($r.Code -eq 400)

    $r = CallApi $baseA 'PUT' '/tools.php' $tokA @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check 'PUT -> 405' ($r.Code -eq 405)
    Check '方法错误码 METHOD_NOT_ALLOWED' ([string]$r.Json.error -eq 'METHOD_NOT_ALLOWED')

    Write-Output '=== 工具参数非法 -> 400；语义失败仍是 200 信封 ==='
    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'cast_chart'; args = @{ coins = @(1, 2, 3, 4, 5, 6) } }
    Check '非法爻值 -> 400' ($r.Code -eq 400)
    Check '非法爻值错误码 INVALID_COINS' ([string]$r.Json.error -eq 'INVALID_COINS')
    Check '非法爻值带 suggested' (@($r.Json.suggested) -contains 'cast_chart')
    Check '非法爻值不带内部文案' (-not ($r.Raw -match 'Exception|src\\|爻值只能是'))

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'cast_chart'; args = @{ coins = @(7, 8, 9) } }
    Check '爻值个数不对 -> 400' ($r.Code -eq 400)
    Check '爻值个数不对错误码 INVALID_COINS' ([string]$r.Json.error -eq 'INVALID_COINS')

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'cast_chart'; args = @{ coins = @(7, 8, 9, 6, 7, 8) } }
    Check '合法爻值 -> 200' ($r.Code -eq 200 -and $r.Json.ok -eq $true)

    # 没有 case 就没有排盘：这是“语义失败”，模型要据此先 cast_chart，所以仍回 200 信封
    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'inspect_chart'; args = @{} }
    Check '缺排盘仍是 200 信封' ($r.Code -eq 200)
    Check '缺排盘错误码 NO_CHART' ([string]$r.Json.error -eq 'NO_CHART')
    Check '缺排盘带 suggested' (@($r.Json.suggested) -contains 'cast_chart')

    Write-Output '=== 未认证不加载知识库（server E：站点里没有 kb/）==='
    StartApp 18105 $siteNoKb @{}
    $baseE = 'http://127.0.0.1:18105'
    WaitReady $baseE
    $r = CallApi $baseE 'POST' '/tools.php' '' @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '无 kb 站点未认证 -> 401（不是 500）' ($r.Code -eq 401)

    Write-Output '=== 会话工具调用配额（server B：每 session 2 次）==='
    StartApp 18102 $site @{ LIUYAO_MAX_TOOL_CALLS_PER_SESSION = '2' }
    $baseB = 'http://127.0.0.1:18102'
    WaitReady $baseB
    $tokB = GetToken $baseB
    $r1 = CallApi $baseB 'POST' '/tools.php' $tokB @{ tool = 'search_references'; args = @{ query = '用神' } }
    $r2 = CallApi $baseB 'POST' '/tools.php' $tokB @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    $r3 = CallApi $baseB 'POST' '/tools.php' $tokB @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '会话内前 2 次工具调用 -> 200' ($r1.Code -eq 200 -and $r2.Code -eq 200)
    Check '第 3 次 -> 429' ($r3.Code -eq 429)
    Check '会话工具配额错误码 QUOTA_EXCEEDED' ([string]$r3.Json.error -eq 'QUOTA_EXCEEDED')

    Write-Output '=== 每 IP 每分钟配额（server C：每 IP 2 次/分钟）==='
    StartApp 18103 $site @{ LIUYAO_MAX_TOOL_REQ_PER_MIN_IP = '2' }
    $baseC = 'http://127.0.0.1:18103'
    WaitReady $baseC
    $tokC = GetToken $baseC
    $r1 = CallApi $baseC 'POST' '/tools.php' $tokC @{ tool = 'search_references'; args = @{ query = '用神' } }
    $r2 = CallApi $baseC 'POST' '/tools.php' $tokC @{ tool = 'search_references'; args = @{ query = '用神' } }
    $r3 = CallApi $baseC 'POST' '/tools.php' $tokC @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check 'IP 分钟前 2 次 -> 200' ($r1.Code -eq 200 -and $r2.Code -eq 200)
    Check '第 3 次 -> 429' ($r3.Code -eq 429)
    Check 'IP 分钟限流错误码 RATE_LIMITED' ([string]$r3.Json.error -eq 'RATE_LIMITED')
    $tokC2 = GetToken $baseC
    $r4 = CallApi $baseC 'POST' '/tools.php' $tokC2 @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '换令牌后仍被 IP 分钟限流' ($r4.Code -eq 429)

    Write-Output '=== 请求体上限（server D：300 字节）==='
    StartApp 18104 $site @{ LIUYAO_MAX_TOOL_PAYLOAD_BYTES = '300' }
    $baseD = 'http://127.0.0.1:18104'
    WaitReady $baseD
    $tokD = GetToken $baseD
    $big = @{ tool = 'audit_draft'; args = @{ draft = ('x' * 600) } }
    $r = CallApi $baseD 'POST' '/tools.php' $tokD $big
    Check '超大请求体 -> 413' ($r.Code -eq 413)
    Check '超大错误码 PAYLOAD_TOO_LARGE' ([string]$r.Json.error -eq 'PAYLOAD_TOO_LARGE')

    Write-Output '=== 检索词白名单（server A）==='
    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'search_references'; args = @{ terms = @('用神', '根本不在词表里的生造词') } }
    Check '生造词不报错，仍是 200' ($r.Code -eq 200 -and $r.Json.ok -eq $true)
    Check '生造词被丢弃，只留词表内术语' ((@($r.Json.data.terms) -join ',') -eq '用神')
    Check '丢弃的检索词进 warnings' ((@($r.Json.warnings) -join '') -match '已忽略')
    Check '丢弃后仍能检索到片段' (@($r.Json.data.snippets | ForEach-Object { [int]$_.id }) -contains 1)

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'search_references'; args = @{ terms = @('用神', '月建', '日辰', '应期', '旬空') } }
    Check '超出个数上限被截断到 3 个' (@($r.Json.data.terms).Count -eq 3)
    Check '截断的检索词进 warnings' ((@($r.Json.warnings) -join '') -match '上限')

    $r = CallApi $baseA 'POST' '/tools.php' $tokA @{ tool = 'search_references'; args = @{ terms = @('全是生造词甲', '全是生造词乙') } }
    Check '检索词全被丢弃仍是 200 信封' ($r.Code -eq 200 -and $r.Json.ok -eq $true)
    Check '检索词全被丢弃时 terms 为空' (@($r.Json.data.terms).Count -eq 0)
    Check '检索词全被丢弃时不返回片段' (@($r.Json.data.snippets).Count -eq 0)
    Check '检索词全被丢弃时建议改走 lookup_rule' (@($r.Json.next) -contains 'lookup_rule')

    Write-Output '=== 引文字符额度（server F：正好够一次检索）==='
    StartApp 18106 $site @{ LIUYAO_MAX_KB_CHARS_PER_SESSION = "$oneSearchChars" }
    $baseF = 'http://127.0.0.1:18106'
    WaitReady $baseF
    $tokF = GetToken $baseF
    $r = CallApi $baseF 'POST' '/tools.php' $tokF @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '额度内检索回正文' ($r.Json.ok -eq $true -and [string]$r.Json.data.snippets[0].text -match '用神旺相')
    Check '响应不泄漏 kb_chars 内部字段' (-not ($r.Raw -match 'kb_chars'))

    $r = CallApi $baseF 'POST' '/tools.php' $tokF @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '额度用尽后仍返回命中清单' ($r.Code -eq 200 -and @($r.Json.data.snippets).Count -ge 1)
    Check '额度用尽后片段不带正文' ($null -eq @($r.Json.data.snippets)[0].text)
    Check '额度用尽后 snippets 仍是 JSON 数组' ($r.Raw -match '"snippets":\[')
    Check '额度用尽后提示引用额度' ((@($r.Json.warnings) -join '') -match '额度已用尽')
    Check '额度用尽后建议改走 lookup_rule' (@($r.Json.next) -contains 'lookup_rule')

    # 第一次检索已经记过 chunk 1 的 ref，这里要证明"字符额度用尽"能盖过 ref 的存在
    $r = CallApi $baseF 'POST' '/tools.php' $tokF @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '额度用尽后已 ref 过的片段也展开不了' ([string]$r.Json.error -eq 'REFERENCE_BUDGET')
    Check '额度用尽后展开失败不带正文' ($null -eq $r.Json.data)

    Write-Output '=== 原文展开次数（server G：2 次）==='
    StartApp 18107 $site @{ LIUYAO_MAX_KB_CHARS_PER_SESSION = '0'; LIUYAO_MAX_KB_READS_PER_SESSION = '2' }
    $baseG = 'http://127.0.0.1:18107'
    WaitReady $baseG
    $tokG = GetToken $baseG
    $r = CallApi $baseG 'POST' '/tools.php' $tokG @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '字符额度 0 表示不限' ($r.Json.ok -eq $true -and [string]$r.Json.data.snippets[0].text -match '用神旺相')
    $r1 = CallApi $baseG 'POST' '/tools.php' $tokG @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    $r2 = CallApi $baseG 'POST' '/tools.php' $tokG @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '额度内前 2 次展开成功' ($r1.Json.ok -eq $true -and $r2.Json.ok -eq $true)
    Check '第 2 次展开仍带正文' ([string]$r2.Json.data.reference.text -match '用神旺相')
    $r3 = CallApi $baseG 'POST' '/tools.php' $tokG @{ tool = 'read_reference'; args = @{ chunk_id = 1 } }
    Check '第 3 次展开 -> 200 信封' ($r3.Code -eq 200)
    Check '第 3 次展开错误码 REFERENCE_BUDGET' ([string]$r3.Json.error -eq 'REFERENCE_BUDGET')
    Check '第 3 次展开不带正文' ($null -eq $r3.Json.data)
    Check '超出次数后不泄漏内部文案' (-not ($r3.Raw -match 'Exception|src\\|kb reads per session'))

    # read_reference 同时认 chunk_id 和 id（历史别名）；闸若只认 chunk_id，
    # 改用 {"id": N} 就能把次数闸绕空。换新会话单独验一遍。
    $tokG2 = GetToken $baseG
    $r = CallApi $baseG 'POST' '/tools.php' $tokG2 @{ tool = 'search_references'; args = @{ query = '用神' } }
    Check '别名用例：新会话检索成功' ($r.Json.ok -eq $true)
    $b1 = CallApi $baseG 'POST' '/tools.php' $tokG2 @{ tool = 'read_reference'; args = @{ id = 1 } }
    $b2 = CallApi $baseG 'POST' '/tools.php' $tokG2 @{ tool = 'read_reference'; args = @{ id = 1 } }
    $b3 = CallApi $baseG 'POST' '/tools.php' $tokG2 @{ tool = 'read_reference'; args = @{ id = 1 } }
    Check 'id 别名前 2 次展开成功' ($b1.Json.ok -eq $true -and $b2.Json.ok -eq $true)
    Check 'id 别名第 3 次同样被次数闸拦住' ([string]$b3.Json.error -eq 'REFERENCE_BUDGET')

    Write-Output '=== 客户端 IP（server H：默认只信回环）==='
    StartApp 18108 $site @{}
    $baseH = 'http://127.0.0.1:18108'
    WaitReady $baseH
    $tokH = GetToken $baseH

    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH $null
    Check '没有代理头时 source=remote' ([string]$r.Json.data.source -eq 'remote')
    Check '没有代理头时 ip=REMOTE_ADDR' ([string]$r.Json.data.ip -eq '127.0.0.1')
    Check '回环来源被认作可信代理' ($r.Json.data.remote_trusted -eq $true)

    # 令牌绑的是真实 IP，所以"通过代理访问"必须用同一个 X-Real-IP 签发，
    # 否则第一次替换 IP 就被 TOKEN_IP_MISMATCH 拒掉（这本身也证明绑定生效）
    $tokH2 = GetToken $baseH @{ 'X-Real-IP' = '198.51.100.7' }
    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH2 $null @{ 'X-Real-IP' = '198.51.100.7' }
    Check '可信代理给的 X-Real-IP 被采用' ([string]$r.Json.data.source -eq 'real_ip')
    Check 'ip 取到真实客户端' ([string]$r.Json.data.ip -eq '198.51.100.7')

    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH2 $null
    Check '同一令牌换个真实 IP 就被拒' ([string]$r.Json.error -eq 'TOKEN_IP_MISMATCH')

    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH $null @{ 'X-Real-IP' = 'not-an-ip' }
    Check '非法 X-Real-IP 被无视' ([string]$r.Json.data.source -eq 'fallback' -and [string]$r.Json.data.ip -eq '127.0.0.1')

    # 两个头互相校验：一致就采用，矛盾就谁都不信（退回 REMOTE_ADDR）
    $both = @{ 'X-Real-IP' = '198.51.100.9'; 'X-Forwarded-For' = '198.51.100.9' }
    $tokH3 = GetToken $baseH $both
    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH3 $null $both
    Check '两个头一致时 source=real_ip' ([string]$r.Json.data.source -eq 'real_ip')
    Check '两个头一致时取到真实客户端' ([string]$r.Json.data.ip -eq '198.51.100.9')

    $r = CallApi $baseH 'GET' '/tools.php?action=ip' $tokH $null @{ 'X-Real-IP' = '203.0.113.9'; 'X-Forwarded-For' = '198.51.100.10' }
    Check '两个头对不上时标 conflict' ([string]$r.Json.data.source -eq 'conflict')
    Check 'conflict 时退回 REMOTE_ADDR' ([string]$r.Json.data.ip -eq '127.0.0.1')

    Write-Output '=== 客户端 IP（server I：显式不信任任何代理）==='
    StartApp 18109 $site @{ LIUYAO_TRUSTED_PROXIES = '' }
    $baseI = 'http://127.0.0.1:18109'
    WaitReady $baseI
    $tokI = GetToken $baseI
    $r = CallApi $baseI 'GET' '/tools.php?action=ip' $tokI $null @{ 'X-Real-IP' = '198.51.100.7' }
    Check '可信列表为空时连回环都不信' ([string]$r.Json.data.source -eq 'remote')
    Check '此时 ip 仍是 REMOTE_ADDR' ([string]$r.Json.data.ip -eq '127.0.0.1')
    Check 'remote_trusted=false 能让运维看出没配' ($r.Json.data.remote_trusted -eq $false)
} finally {
    foreach ($p in $procs) {
        if ($p -and -not $p.HasExited) {
            Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue
        }
    }
}

Write-Output '========================================'
if ($failures -gt 0) {
    Write-Output "  失败: $failures"
    Write-Output "  日志目录: $tmp"
    exit 1
}
Write-Output '  所有端到端断言通过。'
Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue
exit 0
