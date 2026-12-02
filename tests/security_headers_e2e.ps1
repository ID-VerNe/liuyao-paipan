#requires -Version 7.0
<#
  信息暴露收敛 端到端测试（issue #3 步骤 6）

  - 三个入口（api.php / llm.php / tools.php）都不再回 X-Powered-By（暴露 PHP 版本）；
  - GET /llm.php?action=health 只回 { hasKey }，不回 model / reasoning_effort / base_url；
  - /api.php 内部异常只回通用码，异常文案（如“爻值只能是 6/7/8/9”）不对外；
  - /tools.php 未知异常同理（工具信封用 TOOL_FAILED + 通用文案）；已登记的可公开异常（NO_CHART / KB_NOT_BUILT 等）给安全码 + suggested。

  用法：pwsh -File tests/security_headers_e2e.ps1
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'

$tmp = Join-Path $env:TEMP ('liuyao-info-e2e-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $tmp | Out-Null

# 清理一小时前遗留的失败现场（不碰可能正在运行的其它实例）
Get-ChildItem -Path $env:TEMP -Directory -Filter 'liuyao-info-e2e-*' -ErrorAction SilentlyContinue |
    Where-Object { $_.LastWriteTime -lt (Get-Date).AddHours(-1) } |
    Remove-Item -Recurse -Force -ErrorAction SilentlyContinue

$port = 18096
$base = "http://127.0.0.1:$port"

$env:LIUYAO_SEC_DIR = Join-Path $tmp 'sec'
$env:LIUYAO_SESSION_SECRET = 'e2e-secret-0123456789abcdef0123456789abcdef'
$env:LIUYAO_LLM_BASE = 'http://127.0.0.1:1/unused/v1'
$env:LIUYAO_LLM_KEY = 'sk-dummy-e2e-key'
$env:LIUYAO_LLM_MODEL = 'secret-model-name'
$env:LIUYAO_LLM_REASONING = 'high'
$env:LIUYAO_MAX_REQ_PER_HOUR_IP = '120'
$env:LIUYAO_MAX_REQ_PER_SESSION = '40'
$env:LIUYAO_MAX_TOOL_REQ_PER_MIN_IP = '60'
$env:LIUYAO_MAX_TOOL_CALLS_PER_SESSION = '240'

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

function HasPoweredBy($resp) {
    $h = $resp.Headers
    if ($null -eq $h) { return $false }
    foreach ($k in $h.Keys) {
        if ([string]$k -ieq 'X-Powered-By') { return $true }
    }
    return $false
}

function Call([string]$method, [string]$path, [string]$tok, $payload) {
    $headers = @{}
    if ($tok) { $headers['X-Liuyao-Token'] = $tok }
    $params = @{
        Uri                = "$base$path"
        Method             = $method
        Headers            = $headers
        SkipHttpErrorCheck = $true
        TimeoutSec         = 20
    }
    if ($null -ne $payload) {
        $params.Body = ($payload | ConvertTo-Json -Depth 20 -Compress)
        $params.ContentType = 'application/json'
    }
    $resp = Invoke-WebRequest @params
    $json = $null
    try { $json = $resp.Content | ConvertFrom-Json } catch { }
    [pscustomobject]@{ Code = [int]$resp.StatusCode; Json = $json; Raw = [string]$resp.Content; Resp = $resp }
}

try {
    $p = Start-Process -FilePath 'php' `
        -ArgumentList @('-S', "127.0.0.1:$port", '-t', $Root) `
        -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput (Join-Path $tmp 'app.out') `
        -RedirectStandardError (Join-Path $tmp 'app.err')
    $procs.Add($p) | Out-Null

    $ready = $false
    for ($i = 0; $i -lt 40; $i++) {
        try {
            $r = Invoke-WebRequest -Uri "$base/api.php" -SkipHttpErrorCheck -TimeoutSec 3
            if ($r.StatusCode -eq 200) { $ready = $true; break }
        } catch {
            Start-Sleep -Milliseconds 200
        }
    }
    if (-not $ready) { throw "服务未就绪：$base" }

    $preflight = Call 'GET' '/api.php' '' $null

    Write-Output '=== 响应头：不回 X-Powered-By ==='
    Check '/api.php 无 X-Powered-By' (-not (HasPoweredBy $preflight.Resp))
    Check '/api.php 响应体不含 PHP 版本' (-not ($preflight.Raw -match 'PHP/\d'))

    $s = Call 'GET' '/api.php?action=session' '' $null
    Check 'session 签发 200' ($s.Code -eq 200)
    Check '/api.php?action=session 无 X-Powered-By' (-not (HasPoweredBy $s.Resp))
    $tok = [string]$s.Json.data.token

    $h = Call 'GET' '/llm.php?action=health' '' $null
    Check 'health 200' ($h.Code -eq 200)
    Check '/llm.php 无 X-Powered-By' (-not (HasPoweredBy $h.Resp))

    Write-Output '=== health 只回 hasKey ==='
    $hKeys = @($h.Json.data.PSObject.Properties.Name)
    Check 'health data 只有 hasKey' ($hKeys.Count -eq 1 -and $hKeys[0] -eq 'hasKey')
    Check 'hasKey=true（dummy key 已配）' ($h.Json.data.hasKey -eq $true)
    Check 'body 不含 model 名' (-not ($h.Raw -match 'secret-model-name'))
    Check 'body 不含 reasoning_effort' (-not ($h.Raw -match 'reasoning'))
    Check 'body 不含 base_url' (-not ($h.Raw -match 'base_url'))

    $h2 = Call 'GET' '/tools.php?action=stats' '' $null
    Check 'tools 未认证 401' ($h2.Code -eq 401)
    Check '/tools.php 无 X-Powered-By' (-not (HasPoweredBy $h2.Resp))

    Write-Output '=== /api.php 异常不泄漏内部文案 ==='
    $bad = Call 'POST' '/api.php' '' @{ coins = @(99, 99, 99, 99, 99, 99) }
    Check '非法爻值 -> 500' ($bad.Code -eq 500)
    Check '错误码 SERVER_ERROR' ([string]$bad.Json.error -eq 'SERVER_ERROR')
    Check '不泄漏异常原文' (-not ($bad.Raw -match '爻值只能是'))
    Check '不泄漏类名/路径' (-not ($bad.Raw -match 'InvalidArgument|Exception|src\\'))

    Write-Output '=== /tools.php 工具异常：可公开码 + 通用兜底 ==='
    # 该实例的 root 没有构建知识库索引，read_reference 会抛异常 -> 信封必须只给通用文案
    $r = Call 'POST' '/tools.php' $tok @{ tool = 'read_reference'; args = @{ chunk_id = 999 } }
    $body = [string]$r.Raw
    Check '未检索过的引用被拒' ([string]$r.Json.error -eq 'REFERENCE_FORBIDDEN')
    Check '被拒时不带正文' (-not ($body -match '"text"'))

    # 没有 case 就调 inspect_chart：走 PublicToolException::noChart，给可自纠正的安全码
    $r2 = Call 'POST' '/tools.php' $tok @{ tool = 'inspect_chart'; args = @{} }
    $body2 = [string]$r2.Raw
    Check '可公开异常仍返回 200 信封' ($r2.Code -eq 200)
    Check '可公开异常错误码 NO_CHART' ([string]$r2.Json.error -eq 'NO_CHART')
    Check 'NO_CHART 文案可公开且指向 cast_chart' ([string]$r2.Json.message -match '起卦')
    Check 'NO_CHART 带 suggested' (@($r2.Json.suggested) -contains 'cast_chart')
    Check 'NO_CHART 不可重试' ($r2.Json.retryable -eq $false)
    Check '不泄漏异常原文/类名/路径' (-not ($body2 -match 'Exception|src\\|src/|请先 cast_chart|知识库'))

    # 知识库缺失 -> KB_NOT_BUILT，文案里不能出现命令或路径
    $r3 = Call 'POST' '/tools.php' $tok @{ tool = 'search_references'; args = @{ query = '用神' } }
    $body3 = [string]$r3.Raw
    Check '知识库缺失错误码 KB_NOT_BUILT' ([string]$r3.Json.error -eq 'KB_NOT_BUILT')
    Check 'KB_NOT_BUILT 不带 build 命令/路径' (-not ($body3 -match 'build-kb|\.mjs|/kb|src\\'))
    Check 'KB_NOT_BUILT 带 suggested' (@($r3.Json.suggested) -contains 'lookup_rule')

    Write-Output ''
    if ($failures -gt 0) {
        Write-Output "FAILED: $failures 项"
        exit 1
    }
    Write-Output 'ALL PASS'
    exit 0
} finally {
    foreach ($proc in $procs) {
        if (-not $proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue }
    }
    Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
}
