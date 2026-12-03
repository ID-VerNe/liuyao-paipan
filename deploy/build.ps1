#requires -Version 7.0
<#
  组装虚拟主机部署包。

  产物：
    deploy/public_html/                 可直接上传的站点根目录
    deploy/liuyao-agent-public_html.zip 压缩包（**不含任何密钥配置**）

  重要：包内不再包含 agent-config.local.php。上传后把 deploy/agent-config.example.php
  复制成 agent-config.local.php，放到**站点根目录之外**（优先用环境变量
  LIUYAO_CONFIG_FILE 指过去），再启动站点。包里带了密钥就是一次泄露。
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'
$deployDir = Join-Path $Root 'deploy'
$outDir = Join-Path $deployDir 'public_html'
$zipPath = Join-Path $deployDir 'liuyao-agent-public_html.zip'
$distDir = Join-Path $Root 'liuyao-frontend\dist'
$exampleConfig = Join-Path $deployDir 'agent-config.example.php'

Write-Host "Root: $Root"
if (-not (Test-Path (Join-Path $distDir 'index.html'))) {
    throw "缺少前端构建产物：$distDir\index.html。请先 cd liuyao-frontend && pnpm build"
}
if (-not (Test-Path -LiteralPath $exampleConfig)) {
    throw "缺少配置模板：$exampleConfig"
}

if (Test-Path $outDir) { Remove-Item -LiteralPath $outDir -Recurse -Force }
if (Test-Path $zipPath) { Remove-Item -LiteralPath $zipPath -Force }
New-Item -ItemType Directory -Path $outDir -Force | Out-Null

# 1) 前端静态产物放根目录（index.html / assets）
Copy-Item -Path (Join-Path $distDir '*') -Destination $outDir -Recurse -Force

# 2) PHP 入口（刻意不包含旧 agent.php；新链路只走 api/tools/llm）
foreach ($name in @('api.php', 'tools.php', 'llm.php', 'autoloader.php')) {
    Copy-Item -LiteralPath (Join-Path $Root $name) -Destination $outDir -Force
}

# 2b) 兼容旧主机：根目录仍可能优先执行 index.php，这里只做跳转
Copy-Item -LiteralPath (Join-Path $deployDir 'index.php') -Destination (Join-Path $outDir 'index.php') -Force

# 3) 运行时依赖
foreach ($name in @('src', 'data', 'certs', 'kb', 'skills')) {
    $src = Join-Path $Root $name
    if (-not (Test-Path $src)) { throw "缺少运行时目录：$src" }
    Copy-Item -LiteralPath $src -Destination $outDir -Recurse -Force
}

# 4) 配置模板（**不带真实 key**）：让运维照着它把 agent-config.local.php 放到 Web 根之外
Copy-Item -LiteralPath $exampleConfig -Destination (Join-Path $outDir 'agent-config.example.php') -Force

# 5) Apache 保护规则
Copy-Item -LiteralPath (Join-Path $deployDir 'htaccess.txt') -Destination (Join-Path $outDir '.htaccess') -Force

# 6) 基本校验
$phpFiles = Get-ChildItem -Path $outDir -Filter *.php -File -Recurse
foreach ($php in $phpFiles) {
    $null = & php -l $php.FullName
    if ($LASTEXITCODE -ne 0) { throw "PHP 语法检查失败：$($php.Name)" }
}
if (-not (Test-Path (Join-Path $outDir '.htaccess'))) { throw '.htaccess 未生成' }
if (-not (Test-Path (Join-Path $outDir 'kb\chunks.json'))) { throw 'kb/chunks.json 未打入' }
# 派生文件缺失会让每次请求退回整读 5.7MB（功能正常但性能塌方），打包时直接拦下
foreach ($kbDerived in @('kb\meta.json', 'kb\offsets.json')) {
    if (-not (Test-Path (Join-Path $outDir $kbDerived))) { throw "$kbDerived 未打入：先跑 node tools/kb-shard.mjs" }
}
if (-not (Test-Path (Join-Path $outDir 'data\gua.json'))) { throw 'data/gua.json 未打入' }
if (-not (Test-Path (Join-Path $outDir 'index.html'))) { throw 'index.html 未打入' }
if (-not (Test-Path (Join-Path $outDir 'index.php'))) { throw 'index.php 跳转未打入' }
if (-not (Test-Path (Join-Path $outDir 'host-cleanup.js'))) { throw 'host-cleanup.js 未打入（首页清理宿主机广告的脚本）' }

# 6a) 首页安全头：CSP 是 build 时注入的，产物里没有就等于线上没有（issue #45）。
#     这两条在 CI 里测不到（dist/ 不入库、CI 不打包），所以只能在这里兜住。
$deployHtml = Get-Content -LiteralPath (Join-Path $outDir 'index.html') -Raw
if ($deployHtml -notmatch 'http-equiv="Content-Security-Policy"') {
    throw 'index.html 缺 CSP meta：vite.config.ts 的 injectCsp 插件没生效？重新 pnpm build'
}
# 口径与 tests/security_headers_live.ps1 保持一致：结构化数据（ld+json）和注释里的
# <script> 都不算"内联可执行脚本"，否则将来加 SEO 标记会线上 PASS、打包却 throw。
$htmlNoComments = [regex]::Replace($deployHtml, '(?s)<!--.*?-->', '')
if ($htmlNoComments -match '<script(?![^>]*\bsrc=)(?![^>]*application/ld\+json)[^>]*>') {
    throw 'index.html 里有内联 <script>：会被 script-src ''self'' 挡掉，挪到 public/ 下的独立文件'
}

# 6b) 包里绝不能有配置文件与任何疑似密钥
& pwsh -NoProfile -File (Join-Path $Root 'tools\verify-package.ps1') -Path $outDir
if ($LASTEXITCODE -ne 0) { throw '部署包安全检查未通过（见上面的 [FAIL] / [HIT]）' }

Write-Host "PHP 文件数：$($phpFiles.Count)"
Write-Host "站点文件总大小：$([math]::Round((Get-ChildItem $outDir -Recurse -File | Measure-Object Length -Sum).Sum / 1MB, 2)) MB"

# 7) 打包（tar -a 在 Windows 上生成 zip，能包含 .htaccess）
if (-not (Get-Command tar.exe -ErrorAction SilentlyContinue)) {
    throw 'Windows 上没有 tar.exe，无法打包（Win10 1803+ 自带；也可手动压缩 public_html）'
}
Push-Location $deployDir
try {
    & tar.exe -a -c -f $zipPath 'public_html'
    if ($LASTEXITCODE -ne 0) { throw 'tar 打包失败' }
} finally {
    Pop-Location
}
if (-not (Test-Path $zipPath)) { throw 'zip 未生成' }
Write-Host "部署包：$zipPath"
Write-Host '下一步：把 agent-config.local.php 放到站点根目录之外（或设 LIUYAO_CONFIG_FILE），不要放进 web 根。'
