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

function GetToken([string]$base) {
    $r = Invoke-WebRequest -Uri "$base/api.php?action=session" -SkipHttpErrorCheck -TimeoutSec 10
    if ($r.StatusCode -ne 200) { throw "session 签发失败：HTTP $($r.StatusCode)" }
    $json = $r.Content | ConvertFrom-Json
    if (-not $json.data.token) { throw 'session 响应缺少 token' }
    return [string]$json.data.token
}

function CallApi([string]$base, [string]$method, [string]$path, [string]$tok, $payload) {
    $headers = @{}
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
