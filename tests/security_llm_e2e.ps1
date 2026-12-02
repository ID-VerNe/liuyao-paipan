#requires -Version 7.0
<#
  /llm.php 认证 + 配额 + 预算 端到端测试。

  - 起一个本地 mock 上游（tests/fixtures/mock_upstream.php），只返回固定 JSON；
  - 起多个 php -S 应用实例，每个用独立的 LIUYAO_SEC_DIR 与不同配额上限；
  - 全程 dummy key（sk-dummy-e2e-key），不打真实网关、不消耗真实额度。

  用法：pwsh -File tests/security_llm_e2e.ps1
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'

$tmp = Join-Path $env:TEMP ('liuyao-llm-e2e-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $tmp | Out-Null

# 清理一小时前遗留的失败现场（不碰可能正在运行的其它实例）
Get-ChildItem -Path $env:TEMP -Directory -Filter 'liuyao-llm-e2e-*' -ErrorAction SilentlyContinue |
    Where-Object { $_.LastWriteTime -lt (Get-Date).AddHours(-1) } |
    Remove-Item -Recurse -Force -ErrorAction SilentlyContinue

$mockPort = 18090
$mockBase = "http://127.0.0.1:$mockPort"
$mockLog = Join-Path $tmp 'mock.log'
$usageFile = Join-Path $tmp 'mock-usage.txt'
$failFile = Join-Path $tmp 'mock-fail.txt'
Set-Content -LiteralPath $usageFile -Value '16' -NoNewline
Set-Content -LiteralPath $failFile -Value '0' -NoNewline

$env:MOCK_LOG = $mockLog
$env:MOCK_USAGE_FILE = $usageFile
$env:MOCK_FAIL_FILE = $failFile
$env:MOCK_EXPECTED_AUTH = 'Bearer sk-dummy-e2e-key'
$env:LIUYAO_SESSION_SECRET = 'e2e-secret-0123456789abcdef0123456789abcdef'
$env:LIUYAO_LLM_BASE = "$mockBase/magpie/v1"
$env:LIUYAO_LLM_KEY = 'sk-dummy-e2e-key'
$env:LIUYAO_LLM_MODEL = 'mock-model'
$env:LIUYAO_LLM_REASONING = 'low'

$defaultLimits = @{
    LIUYAO_MAX_REQ_PER_SESSION   = '40'
    LIUYAO_MAX_REQ_PER_HOUR_IP   = '120'
    LIUYAO_MAX_TOKENS_PER_IP_DAY = '150000'
    LIUYAO_MAX_TOKENS_GLOBAL_DAY = '1500000'
    LIUYAO_MAX_TOOLS             = '16'
    LIUYAO_MAX_MESSAGES          = '50'
    LIUYAO_MAX_INPUT_CHARS       = '120000'
    LIUYAO_MAX_OUTPUT_TOKENS     = '4096'
}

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

function StartPhpServer([string[]]$phpArgs, [string]$outPrefix) {
    $p = Start-Process -FilePath 'php' `
        -ArgumentList $phpArgs `
        -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput (Join-Path $tmp "$outPrefix.out") `
        -RedirectStandardError (Join-Path $tmp "$outPrefix.err")
    $script:procs.Add($p) | Out-Null
    return $p
}

function StartApp([int]$port, [hashtable]$limits) {
    $env:LIUYAO_SEC_DIR = Join-Path $tmp "sec-$port"
    foreach ($key in $script:defaultLimits.Keys) {
        Set-Item -Path "env:$key" -Value $script:defaultLimits[$key]
    }
    foreach ($key in $limits.Keys) {
        Set-Item -Path "env:$key" -Value ([string]$limits[$key])
    }
    return StartPhpServer @('-S', "127.0.0.1:$port", '-t', $Root) "app-$port"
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
        $params.Body = ($payload | ConvertTo-Json -Depth 20 -Compress)
        $params.ContentType = 'application/json'
    }
    $resp = Invoke-WebRequest @params
    $json = $null
    try { $json = $resp.Content | ConvertFrom-Json } catch { }
    [pscustomobject]@{ Code = [int]$resp.StatusCode; Json = $json; Raw = [string]$resp.Content }
}

function MockCount {
    if (-not (Test-Path -LiteralPath $mockLog)) { return 0 }
    return @(Get-Content -LiteralPath $mockLog).Count
}

function LastMockEntry {
    $line = Get-Content -LiteralPath $mockLog | Select-Object -Last 1
    return $line | ConvertFrom-Json
}

$toolNames = @(
    'classify_question', 'get_current_time', 'resolve_date', 'cast_chart', 'inspect_chart',
    'resolve_yongshen', 'get_facts', 'lookup_rule', 'search_references', 'read_reference',
    'save_draft', 'audit_draft', 'submit_report', 'ask_user'
)
$tools = @($toolNames | ForEach-Object {
    @{ type = 'function'; function = @{ name = $_; parameters = @{ type = 'object'; properties = @{ _ = @{ type = 'string' } } } } }
})
$validBody = @{
    messages    = @(
        @{ role = 'system'; content = '你是六爻解卦 Agent' },
        @{ role = 'user'; content = '今晚几点跑步比较合适' }
    )
    tools       = $tools
    tool_choice = 'auto'
    max_tokens  = 99999
}

try {
    # mock 上游
    $null = StartPhpServer @('-S', "127.0.0.1:$mockPort", (Join-Path $PSScriptRoot 'fixtures\mock_upstream.php')) 'mock'
    WaitReady $mockBase

    Write-Output '=== 认证与请求校验（server A）==='
    $null = StartApp 18091 @{}
    $baseA = 'http://127.0.0.1:18091'
    WaitReady $baseA
    $tokA = GetToken $baseA

    $before = MockCount
    $r = CallApi $baseA 'POST' '/llm.php' '' @{ messages = @(@{ role = 'user'; content = 'hi' }) }
    Check '无令牌 -> 401' ($r.Code -eq 401)
    Check '无令牌错误码 UNAUTHORIZED' ([string]$r.Json.error -eq 'UNAUTHORIZED')

    $r = CallApi $baseA 'POST' '/llm.php' 'v1.e30.bogus' @{ messages = @(@{ role = 'user'; content = 'hi' }) }
    Check '伪造令牌 -> 401' ($r.Code -eq 401)
    Check '未认证不打上游' ((MockCount) -eq $before)

    $r = CallApi $baseA 'POST' '/llm.php' $tokA $validBody
    Check '合法令牌 -> 200' ($r.Code -eq 200)
    Check '返回 mock 内容' ([string]$r.Json.choices[0].message.content -eq 'MOCK_OK')
    $last = LastMockEntry
    Check '上游收到 dummy key' ($last.auth_matches -eq $true)
    Check '服务端封顶 max_tokens=4096' ([int]$last.payload.max_tokens -eq 4096)
    Check '客户端 max_tokens 被忽略' ([int]$last.payload.max_tokens -ne 99999)
    Check '模型由服务端决定' ([string]$last.payload.model -eq 'mock-model')
    Check '工具原样转发' (@($last.payload.tools).Count -eq 14)

    $r = CallApi $baseA 'POST' '/llm.php' $tokA @{ messages = @(@{ role = 'user'; content = 'hi' }); stream = $true }
    Check 'stream:true -> 400' ($r.Code -eq 400)
    Check 'stream 错误码 STREAM_DISABLED' ([string]$r.Json.error -eq 'STREAM_DISABLED')

    $r = CallApi $baseA 'POST' '/llm.php' $tokA @{
        messages = @(@{ role = 'user'; content = 'hi' })
        tools    = @(@{ type = 'function'; function = @{ name = 'shell_exec' } })
    }
    Check '非白名单工具 -> 400' ($r.Code -eq 400)
    Check '工具错误码 TOOL_NOT_ALLOWED' ([string]$r.Json.error -eq 'TOOL_NOT_ALLOWED')

    $r = CallApi $baseA 'POST' '/llm.php' $tokA @{
        messages = @(@{ role = 'user'; content = ('x' * 41000) })
    }
    Check '单条超长 -> 400' ($r.Code -eq 400)
    Check '长度错误码 MESSAGE_TOO_LONG' ([string]$r.Json.error -eq 'MESSAGE_TOO_LONG')

    $r = CallApi $baseA 'POST' '/llm.php' $tokA @{ messages = 'not-an-array' }
    Check 'messages 非数组 -> 400' ($r.Code -eq 400)

    $r = CallApi $baseA 'POST' '/llm.php' $tokA @{
        messages     = @(@{ role = 'user'; content = 'hi' })
        tools        = $tools
        tool_choice  = 'required'
    }
    Check 'tool_choice=required -> 400' ($r.Code -eq 400)
    Check 'tool_choice 错误码 BAD_TOOL_CHOICE' ([string]$r.Json.error -eq 'BAD_TOOL_CHOICE')

    $health = Invoke-WebRequest -Uri "$baseA/llm.php?action=health" -SkipHttpErrorCheck -TimeoutSec 10
    Check 'health 无令牌可访问' ($health.StatusCode -eq 200)
    Check 'health hasKey=true' (((($health.Content | ConvertFrom-Json).data).hasKey) -eq $true)

    Write-Output '=== 会话配额（server C：每 session 2 次）==='
    $null = StartApp 18093 @{ LIUYAO_MAX_REQ_PER_SESSION = '2'; LIUYAO_MAX_REQ_PER_HOUR_IP = '100' }
    $baseC = 'http://127.0.0.1:18093'
    WaitReady $baseC
    $tokC = GetToken $baseC
    $cBefore = MockCount
    $r1 = CallApi $baseC 'POST' '/llm.php' $tokC $validBody
    $r2 = CallApi $baseC 'POST' '/llm.php' $tokC $validBody
    $r3 = CallApi $baseC 'POST' '/llm.php' $tokC $validBody
    Check '会话内前 2 次 -> 200' ($r1.Code -eq 200 -and $r2.Code -eq 200)
    Check '第 3 次 -> 429' ($r3.Code -eq 429)
    Check '会话配额错误码 QUOTA_EXCEEDED' ([string]$r3.Json.error -eq 'QUOTA_EXCEEDED')
    Check '被拒请求不打上游' ((MockCount) -eq ($cBefore + 2))

    Write-Output '=== 每 IP 小时配额（server D：每 IP 2 次）==='
    $null = StartApp 18094 @{ LIUYAO_MAX_REQ_PER_SESSION = '100'; LIUYAO_MAX_REQ_PER_HOUR_IP = '2' }
    $baseD = 'http://127.0.0.1:18094'
    WaitReady $baseD
    $tokD = GetToken $baseD
    $r1 = CallApi $baseD 'POST' '/llm.php' $tokD $validBody
    $r2 = CallApi $baseD 'POST' '/llm.php' $tokD $validBody
    $r3 = CallApi $baseD 'POST' '/llm.php' $tokD $validBody
    Check 'IP 小时前 2 次 -> 200' ($r1.Code -eq 200 -and $r2.Code -eq 200)
    Check '第 3 次 -> 429' ($r3.Code -eq 429)
    Check 'IP 限流错误码 RATE_LIMITED' ([string]$r3.Json.error -eq 'RATE_LIMITED')

    # 换一个新会话令牌也绕不开按 IP 的限流
    $tokD2 = GetToken $baseD
    $r4 = CallApi $baseD 'POST' '/llm.php' $tokD2 $validBody
    Check '换令牌后仍被 IP 限流' ($r4.Code -eq 429)
    Check '换令牌错误码仍为 RATE_LIMITED' ([string]$r4.Json.error -eq 'RATE_LIMITED')

    Write-Output '=== 全局日预算熔断（server B：1500 token）==='
    Set-Content -LiteralPath $usageFile -Value '1000' -NoNewline
    $null = StartApp 18092 @{ LIUYAO_MAX_TOKENS_GLOBAL_DAY = '1500'; LIUYAO_MAX_REQ_PER_SESSION = '10'; LIUYAO_MAX_REQ_PER_HOUR_IP = '50' }
    $baseB = 'http://127.0.0.1:18092'
    WaitReady $baseB
    $tokB = GetToken $baseB
    $bBefore = MockCount
    $r1 = CallApi $baseB 'POST' '/llm.php' $tokB $validBody
    Check '首次调用 -> 200' ($r1.Code -eq 200)
    $r2 = CallApi $baseB 'POST' '/llm.php' $tokB $validBody
    Check '预算耗尽 -> 503' ($r2.Code -eq 503)
    Check '预算错误码 BUDGET_EXHAUSTED' ([string]$r2.Json.error -eq 'BUDGET_EXHAUSTED')
    Check '预算提示明确是本地预算' ([string]$r2.Json.message -like '*本地全局日 token 预算*')
    Check '熔断后不再打上游' ((MockCount) -eq ($bBefore + 1))

    Write-Output '=== 关闭日预算（server E：0 = 不限）==='
    Set-Content -LiteralPath $usageFile -Value '1000000' -NoNewline
    $null = StartApp 18095 @{
        LIUYAO_MAX_TOKENS_PER_IP_DAY = '0'
        LIUYAO_MAX_TOKENS_GLOBAL_DAY = '0'
        LIUYAO_MAX_REQ_PER_SESSION   = '10'
        LIUYAO_MAX_REQ_PER_HOUR_IP   = '50'
    }
    $baseE = 'http://127.0.0.1:18095'
    WaitReady $baseE
    $tokE = GetToken $baseE
    $eBefore = MockCount
    $r1 = CallApi $baseE 'POST' '/llm.php' $tokE $validBody
    $r2 = CallApi $baseE 'POST' '/llm.php' $tokE $validBody
    Check '关闭预算后首次调用 -> 200' ($r1.Code -eq 200)
    Check '记录 1M usage 后第二次仍 -> 200' ($r2.Code -eq 200)
    Check '关闭预算后请求都打到了上游' ((MockCount) -eq ($eBefore + 2))

    Write-Output '=== 上游失败要把预留退回去（server F：全局预算 600）==='
    # 一次最小请求的估算 ≈ 520 token；预算 600 只够一次。
    # 若失败请求没有退款，第二次就会被自己的第一次预留挤爆 -> 这就是本用例要抓的回归。
    Set-Content -LiteralPath $usageFile -Value '16' -NoNewline
    Set-Content -LiteralPath $failFile -Value '1' -NoNewline
    $null = StartApp 18096 @{
        LIUYAO_MAX_TOKENS_GLOBAL_DAY = '600'
        LIUYAO_MAX_REQ_PER_SESSION   = '10'
        LIUYAO_MAX_REQ_PER_HOUR_IP   = '50'
    }
    $baseF = 'http://127.0.0.1:18096'
    WaitReady $baseF
    $tokF = GetToken $baseF
    $rF1 = CallApi $baseF 'POST' '/llm.php' $tokF $validBody
    Check '上游 500 -> 502' ($rF1.Code -eq 502)
    Check '错误码 LLM_ERROR' ([string]$rF1.Json.error -eq 'LLM_ERROR')
    Set-Content -LiteralPath $failFile -Value '0' -NoNewline
    $rF2 = CallApi $baseF 'POST' '/llm.php' $tokF $validBody
    Check '失败请求的预留已退回，第二次 -> 200' ($rF2.Code -eq 200) "(HTTP $($rF2.Code), error=$($rF2.Json.error))"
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
