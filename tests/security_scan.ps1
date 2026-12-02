#requires -Version 7.0
<#
  scan-secrets.ps1 的双向测试（issue #3 后续清理 · 主题 1）

  - 应命中：真正的密钥写法（sk- / api_key / JSON / .env / 私钥块 / 高熵串 / base64 块）
  - 不应命中：占位符、变量引用、全小写 hash、长 URL、证书 pem、已登记的白名单 dummy、锁文件
  - 另外确认：路径写错时 exit 2，不静默空扫

  测试样本全部写到临时目录，用完即删。本文件里的样本串都按片段拼装，
  免得它自己成为默认扫描的命中项（踩过一次：测试文件被自己的规则扫到）。
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'
$scanner = Join-Path $Root 'tools/scan-secrets.ps1'

$tmp = Join-Path $env:TEMP ('liuyao-scan-test-' + [guid]::NewGuid().ToString('N'))
$hitDir = Join-Path $tmp 'hit'
$safeDir = Join-Path $tmp 'safe'
New-Item -ItemType Directory -Force -Path $hitDir, $safeDir | Out-Null

$failures = 0
function Check([string]$name, [bool]$cond, [string]$detail = '') {
    if ($cond) {
        Write-Output "  [PASS] $name"
        return
    }
    $script:failures += 1
    Write-Output "  [FAIL] $name $detail"
}

function RunScan([string[]]$paths, [string[]]$allow = @()) {
    $scanArgs = @('-NoProfile', '-File', $scanner)
    if ($paths.Count -gt 0) {
        $scanArgs += @('-Path', ($paths -join ','))
    }
    if ($allow.Count -gt 0) {
        $scanArgs += @('-Allowlist', ($allow -join ','))
    }
    $out = & pwsh @scanArgs 2>&1
    return [pscustomobject]@{ Code = $LASTEXITCODE; Text = ($out -join "`n") }
}

# 样本按片段拼装（写完就是完整密钥，但本文件里不出现整串）
$sampleSk    = 'sk-' + 'live-abcdefghijklmnopqrstuvwx'
$sampleYaml  = 'Zx8Qm2Lp9Rt4' + 'Vy7Bw1Ns6Kd3Hf5Gj0Ca'
$sampleJson  = 'ghp_' + 'AbCdEfGhIjKlMnOp' + 'QrStUvWxYz0123456789'
$sampleEnv   = 'abcd1234efgh5678' + 'ijkl9012mnop3456'
$sampleEntropy = 'Qm8Lp3Rt7Vy2' + 'Bw9Ns4Kd6Hf1Gj5Ca0Ze'
$sampleB64   = 'QUJDREVGR0hJSktMTU5P' + 'UFFSU1RVVldYWVowMTIzNDU2Nzg5'

try {
    Write-Output '=== 应命中的写法 ==='
    Set-Content -LiteralPath (Join-Path $hitDir 'a.php') -Value ("<?php `$k = '" + $sampleSk + "';") -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'b.yaml') -Value ('api_key: "' + $sampleYaml + '"') -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'c.json') -Value ('{' + '"token"' + ': "' + $sampleJson + '"}') -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir '.env') -Value ('LIUYAO_LLM_KEY=' + $sampleEnv) -NoNewline
    $pem = "-----BEGIN " + "RSA PRIVATE KEY-----`nMIIBOgIBAAJBAK`n-----END RSA PRIVATE KEY-----"
    Set-Content -LiteralPath (Join-Path $hitDir 'd.txt') -Value $pem -NoNewline
    # PKCS#8 加密私钥头，和上面只差一个前缀词，不能漏
    $pemEnc = "-----BEGIN " + "ENCRYPTED PRIVATE KEY-----`nMIIBOgIBAAJBAK`n-----END ENCRYPTED PRIVATE KEY-----"
    Set-Content -LiteralPath (Join-Path $hitDir 'g.txt') -Value $pemEnc -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'e.ini') -Value ("`$x = '" + $sampleEntropy + "';") -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'f.js') -Value ('$blob = "' + $sampleB64 + '";') -NoNewline

    $r = RunScan @($hitDir)
    Check '命中目录 exit 1' ($r.Code -eq 1) "(exit=$($r.Code))"
    $hits = @($r.Text -split "`n" | Where-Object { $_ -match '\[HIT\]' })
    Check '至少 7 处命中' ($hits.Count -ge 7) "(实际 $($hits.Count))"
    Check '命中 sk- 规则' ($r.Text -match '规则=sk- 前缀密钥')
    Check '命中 api_key 规则' ($r.Text -match '规则=硬编码 api_key 赋值')
    Check '命中 JSON 规则' ($r.Text -match '规则=JSON 里的密钥字段')
    Check '命中 env 规则' ($r.Text -match '规则=env 风格密钥赋值')
    Check '命中私钥块规则' ($r.Text -match '规则=私钥块')
    Check 'PKCS#8 加密私钥头也被报' ($r.Text -match 'g\.txt.*规则=私钥块')
    Check '命中高熵规则' ($r.Text -match '规则=高熵字符串')
    Check '命中 base64 规则' ($r.Text -match '规则=Base64 密钥块')
    Check '输出不打印命中的值' (-not ($r.Text -match [regex]::Escape($sampleSk)))

    # pem 后缀里的私钥块必须仍被抓住（证书会静音高熵规则，但不能连私钥一起放过）
    Set-Content -LiteralPath (Join-Path $hitDir 'leaked.pem') -Value $pem -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'leaked-enc.pem') -Value $pemEnc -NoNewline
    Set-Content -LiteralPath (Join-Path $hitDir 'ca.pem') -Value $sampleB64 -NoNewline
    $rPem = RunScan @($hitDir)
    Check 'pem 里的私钥块仍被报' ($rPem.Text -match 'leaked\.pem.*规则=私钥块')
    Check 'pem 里的加密私钥块仍被报' ($rPem.Text -match 'leaked-enc\.pem.*规则=私钥块')
    Check 'pem 里的普通 base64 不误报' (-not ($rPem.Text -match 'ca\.pem'))

    Write-Output '=== 不应误报的写法 ==='
    Set-Content -LiteralPath (Join-Path $safeDir 'a.php') -Value "<?php `$k = 'CHANGE_ME';" -NoNewline
    Set-Content -LiteralPath (Join-Path $safeDir 'b.php') -Value "<?php `$token = `$issued['token'];" -NoNewline
    # 全小写 hash：熵够但字符类别只有 2，不能被当成密钥
    Set-Content -LiteralPath (Join-Path $safeDir 'c.txt') -Value ('a3f5c9d1e7b2a4f6' + 'c8d0e1f2a3b4c5d6e7f8a9b0') -NoNewline
    # 长 URL（全小写、无数字）
    Set-Content -LiteralPath (Join-Path $safeDir 'd.md') -Value 'https://example.com/some/very/long/path/segments/abcdefghijklmnop' -NoNewline
    # 证书 pem：大段 base64 不按“高熵/Base64 块”报（否则 200KB 的 CA 包全是命中），
    # 但私钥块照样要报 —— 下面单独测
    Set-Content -LiteralPath (Join-Path $safeDir 'cacert.pem') -Value $sampleB64 -NoNewline
    # 已登记的白名单 dummy
    Set-Content -LiteralPath (Join-Path $safeDir 'e.ps1') -Value "`$env:LIUYAO_SESSION_SECRET = 'e2e-secret-0123456789abcdef0123456789abcdef'" -NoNewline
    Set-Content -LiteralPath (Join-Path $safeDir 'f.ps1') -Value "`$env:LIUYAO_LLM_KEY = 'sk-dummy-e2e-key'" -NoNewline
    # 中文长句
    Set-Content -LiteralPath (Join-Path $safeDir 'g.md') -Value '用神取世爻，动爻化回头克要结合月建日辰判断旺衰。' -NoNewline
    # 锁文件整份跳过
    Set-Content -LiteralPath (Join-Path $safeDir 'pnpm-lock.yaml') -Value ('resolution: {integrity: sha512-' + $sampleB64 + '}') -NoNewline

    $r = RunScan @($safeDir)
    Check '干净目录 exit 0' ($r.Code -eq 0) "(exit=$($r.Code))"
    Check '干净目录 0 命中' (-not ($r.Text -match '\[HIT\]')) $r.Text

    Write-Output '=== 路径写错必须失败 ==='
    $r = RunScan @((Join-Path $tmp 'no-such-dir'))
    Check '不存在的路径 exit 2' ($r.Code -eq 2) "(exit=$($r.Code))"

    Write-Output ''
    if ($failures -gt 0) {
        Write-Output "FAILED: $failures 项"
        exit 1
    }
    Write-Output 'ALL PASS'
    exit 0
} finally {
    Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
}
