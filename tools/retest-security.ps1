#requires -Version 7.0
<#
  线上安全复测（issue #3 步骤 7）

  把 deploy/SECURITY-CHECKLIST.md 里“部署后”那段自动跑一遍：
    - 三个入口的响应头不带 X-Powered-By；
    - /llm.php?action=health 只回 hasKey；
    - /tools.php 无令牌 401、带令牌只回统计计数；
    - /tools.php 的 read_reference 只能展开本次会话检索过的片段；
    - /api.php 内部异常只回通用错误码；
    - 受保护路径（kb/ src/ certs/ agent-config* agent*.php …）不能直接访问。

  不向 /llm.php POST 任何请求：复测不消耗模型额度。
  不读写本地配置文件，不假设任何域名。

  用法：
    pwsh -File tools/retest-security.ps1 -BaseUrl https://example.com
    pwsh -File tools/retest-security.ps1 -BaseUrl https://example.com -SkipTlsCheck
    # 本地 php -S 自测（开发服务器不执行 .htaccess，跳过目录保护那段）：
    pwsh -File tools/retest-security.ps1 -BaseUrl http://127.0.0.1:18097 -SkipPathChecks
#>
param(
    [Parameter(Mandatory = $true)]
    [string]$BaseUrl,
    [switch]$SkipTlsCheck,
    [switch]$SkipPathChecks,
    [int]$TimeoutSec = 15
)

$ErrorActionPreference = 'Stop'
$BaseUrl = $BaseUrl.TrimEnd('/')

if ($SkipTlsCheck) {
    # 只影响本次进程的 curl 调用；离线自签证书场景用
    $PSDefaultParameterValues['Invoke-WebRequest:SkipCertificateCheck'] = $true
}

$pass = 0
$fail = 0
$rows = [System.Collections.Generic.List[object]]::new()

function Record([string]$area, [string]$name, [bool]$cond, [string]$detail = '') {
    if ($cond) {
        $script:pass += 1
        $script:rows.Add([pscustomobject]@{ Area = $area; Result = 'PASS'; Check = $name; Detail = $detail })
    } else {
        $script:fail += 1
        $script:rows.Add([pscustomobject]@{ Area = $area; Result = 'FAIL'; Check = $name; Detail = $detail })
    }
}

function HasHeader($resp, [string]$name) {
    if ($null -eq $resp -or $null -eq $resp.Headers) { return $false }
    foreach ($k in $resp.Headers.Keys) {
        if ([string]$k -ieq $name) { return $true }
    }
    return $false
}

function Call([string]$method, [string]$path, [string]$token = '', $body = $null) {
    $headers = @{}
    if ($token) { $headers['X-Liuyao-Token'] = $token }
    $params = @{
        Uri                = "$BaseUrl$path"
        Method             = $method
        Headers            = $headers
        SkipHttpErrorCheck = $true
        TimeoutSec         = $TimeoutSec
    }
    if ($null -ne $body) {
        $params.Body = ($body | ConvertTo-Json -Depth 10 -Compress)
        $params.ContentType = 'application/json'
    }
    try {
        $resp = Invoke-WebRequest @params
    } catch {
        return [pscustomobject]@{ Code = -1; Json = $null; Raw = ''; Resp = $null; Error = $_.Exception.Message }
    }
    $json = $null
    try { $json = $resp.Content | ConvertFrom-Json } catch { }
    [pscustomobject]@{ Code = [int]$resp.StatusCode; Json = $json; Raw = [string]$resp.Content; Resp = $resp; Error = '' }
}

Write-Output "复测目标：$BaseUrl"
Write-Output ''

# ---------------------------------------------------------------- 基本可用性
$api = Call 'GET' '/api.php'
Record '入口' '/api.php 返回 200' ($api.Code -eq 200) "HTTP $($api.Code)"
Record '入口' '/api.php 返回 JSON' ($null -ne $api.Json) '（若返回 HTML，多半是 WAF/JS challenge 拦了这三个路径）'

$session = Call 'GET' '/api.php?action=session'
Record '入口' '/api.php?action=session 返回 200' ($session.Code -eq 200) "HTTP $($session.Code)"
$token = [string]($session.Json.data.token ?? '')
Record '入口' 'session 响应带 token' ($token -ne '')

# ---------------------------------------------------------------- 响应头
Record '响应头' '/api.php 无 X-Powered-By' (-not (HasHeader $api.Resp 'X-Powered-By'))
Record '响应头' '/api.php?action=session 无 X-Powered-By' (-not (HasHeader $session.Resp 'X-Powered-By'))

$health = Call 'GET' '/llm.php?action=health'
Record '响应头' '/llm.php?action=health 返回 200' ($health.Code -eq 200) "HTTP $($health.Code)"
Record '响应头' '/llm.php 无 X-Powered-By' (-not (HasHeader $health.Resp 'X-Powered-By'))

# ---------------------------------------------------------------- health 只回 hasKey
$hKeys = @(($health.Json.data).PSObject.Properties.Name | Where-Object { $_ })
Record 'health' 'health 的 data 只有 hasKey 一个键' (($hKeys.Count -eq 1) -and ($hKeys[0] -eq 'hasKey')) ("实际键：" + ($hKeys -join ','))
Record 'health' 'hasKey 是布尔值' ($health.Json.data.hasKey -is [bool]) ([string]$health.Json.data.hasKey)
Record 'health' 'health 不含 model / reasoning_effort / base_url' (-not ($health.Raw -match 'reasoning|base_url|"model"'))
Record 'health' 'health 不含 PHP 版本串' (-not ($health.Raw -match 'PHP/\d'))

# ---------------------------------------------------------------- tools 鉴权与最小化
$statsNoToken = Call 'GET' '/tools.php?action=stats'
Record 'tools' 'stats 无令牌 401' ($statsNoToken.Code -eq 401) "HTTP $($statsNoToken.Code)"
Record 'tools' 'stats 无令牌错误码 UNAUTHORIZED' ([string]$statsNoToken.Json.error -eq 'UNAUTHORIZED')
Record '响应头' '/tools.php 无 X-Powered-By' (-not (HasHeader $statsNoToken.Resp 'X-Powered-By'))

$stats = Call 'GET' '/tools.php?action=stats' $token
Record 'tools' 'stats 带令牌 200' ($stats.Code -eq 200) "HTTP $($stats.Code)"
$statsKeys = @(($stats.Json.data).PSObject.Properties.Name | Where-Object { $_ })
Record 'tools' 'stats 只回 chunks/terms/books' (($statsKeys -join ',') -eq 'chunks,terms,books') ("实际键：" + ($statsKeys -join ','))

# ---------------------------------------------------------------- 引用范围
$ref = Call 'POST' '/tools.php' $token @{ tool = 'read_reference'; args = @{ chunk_id = 999999 } }
Record 'tools' 'read_reference 未知 id 返回 200 信封' ($ref.Code -eq 200) "HTTP $($ref.Code)"
Record 'tools' '未知 id 被拒（REFERENCE_FORBIDDEN）' ([string]$ref.Json.error -eq 'REFERENCE_FORBIDDEN')
Record 'tools' '被拒时不返回正文' (-not ($ref.Raw -match '"text"'))

# ---------------------------------------------------------------- api.php 错误体
$badChart = Call 'POST' '/api.php' '' @{ coins = @(99, 99, 99, 99, 99, 99) }
Record '错误体' '非法爻值仍返回 500' ($badChart.Code -eq 500) "HTTP $($badChart.Code)"
Record '错误体' '错误码为 SERVER_ERROR' ([string]$badChart.Json.error -eq 'SERVER_ERROR')
Record '错误体' '不暴露异常原文' (-not ($badChart.Raw -match '爻值只能是'))
Record '错误体' '不暴露类名与源码路径' (-not ($badChart.Raw -match 'Exception|src\\|src/'))

# ---------------------------------------------------------------- 受保护路径
# 开发服务器（php -S）不执行 .htaccess，本地自测时用 -SkipPathChecks 跳过这一段。
if (-not $SkipPathChecks) {
    $protected = @(
        '/kb/chunks.json', '/kb/index.json', '/src/Agent/LlmProxy.php', '/certs/cacert.pem',
        '/data/gua.json', '/skills/liuyao/SKILL.md', '/tests/security_core.php', '/tools/scan-secrets.ps1',
        '/agent-config.local.php', '/agent.php', '/README.md'
    )
    foreach ($path in $protected) {
        $r = Call 'GET' $path
        $code = $r.Code
        $ok = ($code -eq 403 -or $code -eq 404)
        Record '目录保护' "$path 不可直接访问" $ok "HTTP $code"
    }
} else {
    Write-Output '[skip] 目录保护检查（-SkipPathChecks）'
}

# ---------------------------------------------------------------- 汇总
Write-Output ''
$rows | Format-Table -AutoSize -Property Area, Result, Check, Detail | Out-String -Width 200 | Write-Output
Write-Output "通过 $pass 项，失败 $fail 项。"
if ($fail -gt 0) {
    Write-Output '有失败项：先对照 deploy/SECURITY-CHECKLIST.md 里的“不满足时怎么办”，不要直接当线上已安全。'
    exit 1
}
Write-Output '全部通过。'
exit 0
