#requires -Version 7.0
<#
  部署包 / 密钥卫生的自动化测试。

  用临时目录造“合成部署包”，验证：
    - 合规包通过校验；
    - 包里混进 agent-config.local.php / 私钥文件 / 真 key / 缺入口时会被拒绝；
    - 测试用 dummy key 不会被误报；
    - 仓库当前被跟踪的文件里没有疑似真 key。

  用法：pwsh -File tests/security_package.ps1
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'

$tmp = Join-Path $env:TEMP ('liuyao-pkg-test-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $tmp | Out-Null

$verify = Join-Path $Root 'tools\verify-package.ps1'
$scan = Join-Path $Root 'tools\scan-secrets.ps1'
$failures = 0
# 故意拼出来的假 key：运行时拼装，免得这个测试文件自己被扫描器命中
$fakeKey = 'sk-' + 'live0123456789abcdef'

function Check([string]$name, [bool]$cond) {
    if ($cond) {
        Write-Output "  [PASS] $name"
        return
    }
    $script:failures += 1
    Write-Output "  [FAIL] $name"
}

function NewPackage([string]$dir) {
    New-Item -ItemType Directory -Force -Path (Join-Path $dir 'kb') | Out-Null
    New-Item -ItemType Directory -Force -Path (Join-Path $dir 'data') | Out-Null
    $files = @{
        'index.html'      = '<html></html>'
        'index.php'       = "<?php header('Location: /index.html');"
        '.htaccess'       = '# deny rules'
        'api.php'         = '<?php // api'
        'tools.php'       = '<?php // tools'
        'llm.php'         = '<?php // llm'
        'autoloader.php'  = '<?php // autoloader'
        'kb/chunks.json'  = '{}'
        'kb/index.json'   = '{}'
        'data/gua.json'   = '{"gua":[]}'
    }
    foreach ($kv in $files.GetEnumerator()) {
        Set-Content -LiteralPath (Join-Path $dir $kv.Key) -Value $kv.Value -NoNewline
    }
}

function RunVerify([string]$dir) {
    $out = & pwsh -NoProfile -File $verify -Path $dir 2>&1
    return [pscustomobject]@{ Code = $LASTEXITCODE; Text = ($out -join "`n") }
}

try {
    Write-Output '=== 合规部署包 ==='
    $pkg = Join-Path $tmp 'pkg-ok'
    NewPackage $pkg
    $r = RunVerify $pkg
    Check '合规包校验通过（exit 0）' ($r.Code -eq 0)

    Write-Output '=== 包里混进配置文件 ==='
    Copy-Item -LiteralPath (Join-Path $Root 'deploy\agent-config.example.php') -Destination (Join-Path $pkg 'agent-config.local.php')
    $r = RunVerify $pkg
    Check '带 agent-config.local.php 的包被拒' ($r.Code -ne 0)
    Check '拒绝原因指向配置文件' ($r.Text -match '不应打包的配置文件')
    Remove-Item -LiteralPath (Join-Path $pkg 'agent-config.local.php')

    Write-Output '=== 包里混进私钥 / 压缩包 ==='
    Set-Content -LiteralPath (Join-Path $pkg 'certs\server.key') -Value 'not-a-key' -NoNewline -ErrorAction SilentlyContinue
    if (-not (Test-Path (Join-Path $pkg 'certs'))) {
        New-Item -ItemType Directory -Force -Path (Join-Path $pkg 'certs') | Out-Null
        Set-Content -LiteralPath (Join-Path $pkg 'certs\server.key') -Value 'not-a-key' -NoNewline
    }
    $r = RunVerify $pkg
    Check '带 .key 文件的包被拒' ($r.Code -ne 0)
    Remove-Item -LiteralPath (Join-Path $pkg 'certs\server.key')
    Remove-Item -LiteralPath (Join-Path $pkg 'certs')

    Write-Output '=== 包里混进真 key ==='
    Add-Content -LiteralPath (Join-Path $pkg 'tools.php') -Value "`n// const K = '$fakeKey';"
    $r = RunVerify $pkg
    Check '带 sk- 真 key 的包被拒' ($r.Code -ne 0)
    Check '拒绝原因里出现 [HIT]' ($r.Text -match '\[HIT\]')

    Write-Output '=== 测试用 dummy key 不误报 ==='
    $pkgDummy = Join-Path $tmp 'pkg-dummy'
    NewPackage $pkgDummy
    $mk = Join-Path $pkgDummy 'README.txt'
    Set-Content -LiteralPath $mk -Value "测试用: sk-dummy-e2e-key / Bearer sk-dummy-e2e-key" -NoNewline
    $r = RunVerify $pkgDummy
    Check 'dummy key 不触发拒绝' ($r.Code -eq 0)

    Write-Output '=== 缺必需入口 ==='
    $pkgMissing = Join-Path $tmp 'pkg-missing'
    NewPackage $pkgMissing
    Remove-Item -LiteralPath (Join-Path $pkgMissing 'llm.php')
    $r = RunVerify $pkgMissing
    Check '缺 llm.php 的包被拒' ($r.Code -ne 0)
    Check '拒绝原因指向缺失文件' ($r.Text -match '缺少必需文件')

    Write-Output '=== 仓库自检：被跟踪文件里没有疑似真 key ==='
    Push-Location $Root
    try {
        $repoScan = & pwsh -NoProfile -File $scan 2>&1
    } finally {
        Pop-Location
    }
    Check '仓库扫描通过（exit 0）' ($LASTEXITCODE -eq 0)
    Check '仓库扫描确实扫到了文件' (($repoScan -join "`n") -match '扫描文件 [1-9]')

    Write-Output '=== 端到端构建（合成根目录，不需要真 kb/ 与前端 dist）==='
    $fake = Join-Path $tmp 'fake-root'
    foreach ($d in @('deploy', 'tools', 'src', 'data', 'certs', 'kb', 'skills', 'liuyao-frontend\dist')) {
        New-Item -ItemType Directory -Force -Path (Join-Path $fake $d) | Out-Null
    }
    foreach ($f in @('api.php', 'tools.php', 'llm.php', 'autoloader.php')) {
        Copy-Item -LiteralPath (Join-Path $Root $f) -Destination $fake
    }
    foreach ($f in @('build.ps1', 'index.php', 'htaccess.txt', 'agent-config.example.php')) {
        Copy-Item -LiteralPath (Join-Path $Root "deploy\$f") -Destination (Join-Path $fake 'deploy')
    }
    Copy-Item -LiteralPath (Join-Path $Root 'tools\verify-package.ps1') -Destination (Join-Path $fake 'tools')
    Copy-Item -LiteralPath (Join-Path $Root 'tools\scan-secrets.ps1') -Destination (Join-Path $fake 'tools')
    Set-Content -LiteralPath (Join-Path $fake 'src\Dummy.php') -Value '<?php // dummy' -NoNewline
    Set-Content -LiteralPath (Join-Path $fake 'data\gua.json') -Value '{"gua":[]}' -NoNewline
    Set-Content -LiteralPath (Join-Path $fake 'kb\chunks.json') -Value '{}' -NoNewline
    Set-Content -LiteralPath (Join-Path $fake 'kb\index.json') -Value '{}' -NoNewline
    Set-Content -LiteralPath (Join-Path $fake 'liuyao-frontend\dist\index.html') -Value '<html></html>' -NoNewline

    $buildOut = & pwsh -NoProfile -File (Join-Path $fake 'deploy\build.ps1') -Root $fake 2>&1
    $pkgOut = Join-Path $fake 'deploy\public_html'
    Check '构建成功（exit 0）' ($LASTEXITCODE -eq 0)
    Check '产物里没有 agent-config.local.php' (-not (Test-Path (Join-Path $pkgOut 'agent-config.local.php')))
    Check '产物里带配置模板' (Test-Path (Join-Path $pkgOut 'agent-config.example.php'))
    Check '产物里带 .htaccess' (Test-Path (Join-Path $pkgOut '.htaccess'))
    Check 'zip 已生成' (Test-Path (Join-Path $fake 'deploy\liuyao-agent-public_html.zip'))

    Write-Output '=== 端到端构建：源码里混进 key 时应中止 ==='
    Set-Content -LiteralPath (Join-Path $fake 'src\Leak.php') -Value "<?php // `$k = '$fakeKey';" -NoNewline
    $buildOut = & pwsh -NoProfile -File (Join-Path $fake 'deploy\build.ps1') -Root $fake 2>&1
    Check '构建因密钥中止（exit 非 0）' ($LASTEXITCODE -ne 0)
    Check '中止原因指向部署包安全检查' (($buildOut -join "`n") -match '部署包安全检查未通过')
} finally {
    Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Output '========================================'
if ($failures -gt 0) {
    Write-Output "  失败: $failures"
    exit 1
}
Write-Output '  所有部署包检查断言通过。'
exit 0
