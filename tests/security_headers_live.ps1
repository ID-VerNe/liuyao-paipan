#requires -Version 7.0
<#
  线上安全响应头检查（issue #45）

  为什么单独一个脚本：单元测试只能证明"仓库里的 index.html 长这样"，
  证明不了"线上返回的头长这样"。首页 HTML 由宿主机的前置 nginx 直接返回，
  请求到不了 PHP 也到不了 .htaccess，所以这一层只能对真实域名验。

  用法：
    pwsh -File tests/security_headers_live.ps1
    pwsh -File tests/security_headers_live.ps1 -BaseUrl https://liuyao.likesyou.org

  判定分两档，别混：
    - 硬失败（exit 1）：我们自己能控制的部分没做到。
        · 首页没有 CSP meta（build 没注入 / 上传的是旧产物）
        · 首页仍有内联 <script>（和 script-src 'self' 打架）
        · /api.php 出现两条 X-Content-Type-Options（#45 里那个重复头）
        · 任何路径回 X-Powered-By
    - 提示（不影响退出码）：需要前置代理权限才能做到，本仓库管不了。
        · 缺 X-Frame-Options / Strict-Transport-Security
        · 首页 CSP 里没有 frame-ancestors（meta 形式本来就不支持，必须靠头）
#>
param(
    [string]$BaseUrl = 'https://liuyao.likesyou.org'
)

$ErrorActionPreference = 'Stop'

$failures = 0
$warnings = 0

function Check([string]$name, [bool]$cond, [string]$detail = '') {
    if ($cond) {
        Write-Output "  [PASS] $name"
        return
    }
    $script:failures += 1
    Write-Output "  [FAIL] $name $detail"
}

function Note([string]$name, [bool]$ok, [string]$detail = '') {
    if ($ok) {
        Write-Output "  [PASS] $name"
        return
    }
    $script:warnings += 1
    Write-Output "  [WARN] $name $detail"
}

function Fetch([string]$path) {
    $r = Invoke-WebRequest -Uri "$BaseUrl$path" -SkipHttpErrorCheck -TimeoutSec 20
    # Invoke-WebRequest 把同名头合并成逗号串，重复头正是我们要抓的
    $map = @{}
    foreach ($k in $r.Headers.Keys) {
        $v = $r.Headers[$k]
        $map[[string]$k.ToLowerInvariant()] = if ($v -is [array]) { ($v -join ', ') } else { [string]$v }
    }
    [pscustomobject]@{ Code = [int]$r.StatusCode; Body = [string]$r.Content; Headers = $map }
}

<#
  宿主机前置 openresty 上有 WAF，某些出口 IP 直连会拿到 slowAES 挑战页
  （text/html + 引用 /aes.js，正文只有几百字节）。那不是我们的响应，
  在它上面断言"没有 CSP""有内联脚本"全是假失败。

  注意只认**挑战页签名**（正文引用 /aes.js）。曾经用"不是 <!doctype 开头"当兜底，
  结果 502 / 403 / PHP fatal 页全被判成"被 WAF 拦住、没验到"——那是把真故障说成没验，
  比假失败更坏。
#>
function Test-WafChallenge($resp) {
    return ($resp.Body -match '/aes\.js')
}

Write-Output "目标：$BaseUrl"

$rootResp = Fetch '/'
if (Test-WafChallenge $rootResp) {
    Write-Output "  [SKIP] 首页被宿主机 WAF 挑战页拦住（$($rootResp.Body.Length) 字节的 /aes.js 挑战页）"
    Write-Output '         这不是本站的响应，无法据此判断安全头。换出口 IP / 用真实浏览器重跑。'
    Write-Output ''
    Write-Output 'UNVERIFIED: 被 WAF 拦住，没能验证（不是失败）'
    exit 2
}

Write-Output '=== 首页 HTML ==='
Check '首页 200' ($rootResp.Code -eq 200) "实际 $($rootResp.Code)"

$csp = [string]$rootResp.Headers['content-security-policy']
Check '首页通过 meta 下发 CSP（build 注入了）' ($rootResp.Body -match 'http-equiv="Content-Security-Policy"')
if ($rootResp.Body -match 'content="([^"]*default-src[^"]*)"') {
    $meta = $Matches[1]
    Check 'meta CSP 的 script-src 只有 self' ($meta -match "script-src 'self'\s*(?:;|$)")
    Check 'meta CSP 不含 unsafe-inline 的脚本放行' ($meta -notmatch "script-src[^;]*'unsafe-inline'")
    Check 'meta CSP 关掉 object-src' ($meta -match "object-src 'none'")
    Check 'meta CSP 关掉 base-uri' ($meta -match "base-uri 'none'")
}

# 内联脚本会被 script-src 'self' 挡掉，等于清理脚本静默失效——这是硬失败
$inlineScripts = [regex]::Matches($rootResp.Body, '<script(?![^>]*\bsrc=)[^>]*>') | Where-Object {
    $_.Value -notmatch 'application/(ld\+)?json'
}
Check '首页没有内联 <script>（否则会被自己的 CSP 挡掉）' ($inlineScripts.Count -eq 0) "发现 $($inlineScripts.Count) 个"
Check '首页引用了 /host-cleanup.js' ($rootResp.Body -match 'src="/host-cleanup.js"')

Note '首页有 X-Frame-Options' ([bool]$rootResp.Headers['x-frame-options']) '只有响应头能挡点击劫持，需要在 nginx 层加'
Note '站点有 HSTS' ([bool]$rootResp.Headers['strict-transport-security']) 'HSTS 只能由响应头下发，见 deploy/nginx-security-headers.conf'
Note '首页 CSP 带 frame-ancestors' ($csp -match 'frame-ancestors') 'meta 形式不支持 frame-ancestors，只能靠响应头'

Write-Output '=== PHP 入口 ==='
$api = Fetch '/api.php?action=session'
Check '/api.php 200' ($api.Code -eq 200)

# 宿主机前置 openresty 上有 WAF，某些出口 IP 直连会拿到 slowAES 挑战页
# （Content-Type: text/html + /aes.js），不是我们的响应。这时候继续断言只会
# 报出"假失败"——必须自己认出来并说明"这次没验到"。
if (Test-WafChallenge $api) {
    $script:warnings += 1
    Write-Output '  [WARN] 被宿主机 WAF 挑战页拦住（text/html + /aes.js），PHP 入口的头这次没验到'
    Write-Output '         换一个出口 IP / 用真实浏览器重跑，或在主机面板把这三个接口加白'
} else {
    Check '/api.php 返回 JSON（不是错误页 / 挑战页）' ($api.Headers['content-type'] -match 'json') "实际 Content-Type: $($api.Headers['content-type'])"
    Check '/api.php 无 X-Powered-By' (-not $api.Headers.ContainsKey('x-powered-by'))
    Check '/api.php 有 nosniff' ($api.Headers['x-content-type-options'] -match 'nosniff')
    # 两份 nosniff 是 #45 里那个重复头（PHP 一份 + .htaccess 一份），已删掉 .htaccess 里的那份
    $nosniffCount = ([regex]::Matches([string]$api.Headers['x-content-type-options'], 'nosniff')).Count
    Check '/api.php 的 nosniff 只有一条（不是 PHP + .htaccess 重复下发）' ($nosniffCount -eq 1) "实际 $nosniffCount 条"

    $tools = Fetch '/tools.php?action=stats'
    Check '/tools.php 无 X-Powered-By' (-not $tools.Headers.ContainsKey('x-powered-by'))
}

Write-Output '=== 静态资源 ==='
$js = $null
if ($rootResp.Body -match 'src="(/assets/[^"]+\.js)"') {
    $js = Fetch $Matches[1]
    Write-Output "  资源：$($Matches[1])"
    Check '静态 JS 200' ($js.Code -eq 200)
    # /assets/* 由前置 nginx 直接返回，不经过我们的 PHP 和 .htaccess，
    # 所以这条属于"代理层该配好"的东西，不能算我们的硬失败
    Note '静态 JS 有 nosniff' ($js.Headers['x-content-type-options'] -match 'nosniff') '/assets/* 由前置 nginx 直出，这条要在代理层配'
} else {
    Write-Output '  [SKIP] 首页里没找到带哈希的 JS 入口'
}

Write-Output ''
if ($failures -gt 0) {
    Write-Output "FAILED: $failures 项硬失败，$warnings 项提示"
    exit 1
}
Write-Output "PASS（另有 $warnings 项提示：需要前置代理权限，见 deploy/nginx-security-headers.conf）"
exit 0
