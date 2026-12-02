#requires -Version 7.0
<#
  组装虚拟主机部署包。

  产物：
    deploy/public_html/                 可直接上传的站点根目录
    deploy/liuyao-agent-public_html.zip 压缩包（含 .htaccess 与 agent-config.local.php）

  注意：包内含 agent-config.local.php（API Key），不要提交到 git，不要公开分享。
#>
param(
    [string]$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
)

$ErrorActionPreference = 'Stop'
$deployDir = Join-Path $Root 'deploy'
$outDir = Join-Path $deployDir 'public_html'
$zipPath = Join-Path $deployDir 'liuyao-agent-public_html.zip'
$distDir = Join-Path $Root 'liuyao-frontend\dist'
$configFile = Join-Path $Root 'agent-config.local.php'

Write-Host "Root: $Root"
if (-not (Test-Path (Join-Path $distDir 'index.html'))) {
    throw "缺少前端构建产物：$distDir\index.html。请先 cd liuyao-frontend && pnpm build"
}
if (-not (Test-Path $configFile)) {
    throw "缺少 agent-config.local.php，无法组装可运行包。"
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

# 4) 服务端模型配置（敏感；.htaccess 会拒绝直接访问）
Copy-Item -LiteralPath $configFile -Destination (Join-Path $outDir 'agent-config.local.php') -Force

# 5) Apache 保护规则
Copy-Item -LiteralPath (Join-Path $deployDir 'htaccess.txt') -Destination (Join-Path $outDir '.htaccess') -Force

# 6) 基本校验
$phpFiles = Get-ChildItem -Path $outDir -Filter *.php -File
foreach ($php in $phpFiles) {
    $null = & php -l $php.FullName
    if ($LASTEXITCODE -ne 0) { throw "PHP 语法检查失败：$($php.Name)" }
}
if (-not (Test-Path (Join-Path $outDir '.htaccess'))) { throw '.htaccess 未生成' }
if (-not (Test-Path (Join-Path $outDir 'kb\chunks.json'))) { throw 'kb/chunks.json 未打入' }
if (-not (Test-Path (Join-Path $outDir 'data\gua.json'))) { throw 'data/gua.json 未打入' }
if (-not (Test-Path (Join-Path $outDir 'index.html'))) { throw 'index.html 未打入' }
if (-not (Test-Path (Join-Path $outDir 'index.php'))) { throw 'index.php 跳转未打入' }

Write-Host "PHP 文件数：$($phpFiles.Count)"
Write-Host "站点文件总大小：$([math]::Round((Get-ChildItem $outDir -Recurse -File | Measure-Object Length -Sum).Sum / 1MB, 2)) MB"

# 7) 打包（tar -a 在 Windows 上生成 zip，能包含 .htaccess）
Push-Location $deployDir
try {
    & tar.exe -a -c -f $zipPath 'public_html'
    if ($LASTEXITCODE -ne 0) { throw 'tar 打包失败' }
} finally {
    Pop-Location
}
if (-not (Test-Path $zipPath)) { throw 'zip 未生成' }
Write-Host "部署包：$zipPath"
