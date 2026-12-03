#requires -Version 7.0
<#
  校验部署包（deploy/public_html）是否可以上传。

  只做“不该带的东西没带、该带的东西带了”这类硬检查：
    - 不许有 agent-config.local.php（或任何 *.local.php / agent-config*.php / 其备份副本）
    - 不许有 zip / 私钥文件（certs/ 下的 CA 根证书包是必需的，单独放行）
    - 不许有旧入口 agent.php
    - 不许出现疑似密钥（调用 tools/scan-secrets.ps1）
    - 必需入口与运行时文件都在

  用法：pwsh -File tools/verify-package.ps1 -Path deploy/public_html
#>
param(
    [Parameter(Mandatory = $true)]
    [string]$Path,
    [string[]]$Require = @(
        'index.html', 'index.php', '.htaccess',
        'api.php', 'tools.php', 'llm.php', 'autoloader.php',
        'kb/chunks.json', 'kb/index.json', 'kb/meta.json', 'kb/offsets.json', 'data/gua.json',
        'certs/cacert.pem', 'skills/liuyao/SKILL.md',
        'skills/liuyao/references/ruleset.md', 'skills/liuyao/references/prompt-template.md',
        'skills/liuyao/references/yongshen.md'
    )
)

$ErrorActionPreference = 'Stop'

$problems = [System.Collections.Generic.List[string]]::new()
$root = $Path

if (-not (Test-Path -LiteralPath $root -PathType Container)) {
    Write-Output "[FAIL] 目录不存在：$root"
    exit 1
}
$root = (Resolve-Path -LiteralPath $root).Path

# 1) 不许带配置文件（agent-config.example.php 是模板，允许）
Get-ChildItem -LiteralPath $root -Recurse -File -Force -ErrorAction SilentlyContinue |
    Where-Object {
        $_.Name -ne 'agent-config.example.php' -and (
            $_.Name -eq 'agent-config.local.php' -or
            $_.Name -like '*.local.php' -or
            $_.Name -like 'agent-config*'   # 含 .bak / .old / .php 等所有备份与变体
        )
    } |
    ForEach-Object { $problems.Add("不应打包的配置文件：" + $_.FullName.Substring($root.Length).TrimStart('\', '/')) }

# 2) 不许带压缩包 / 私钥文件。
#    certs/*.pem 是运行时必需的 CA 根证书包（Mozilla 公开根证书，不含私钥），单独放行；
#    但里面只要出现私钥块就照样拒绝。
Get-ChildItem -LiteralPath $root -Recurse -File -Force -ErrorAction SilentlyContinue |
    Where-Object {
        if ($_.Extension -in @('.zip', '.7z', '.rar', '.key', '.pfx', '.p12')) { return $true }
        if ($_.Extension -eq '.pem') {
            $rel = $_.FullName.Substring($root.Length).TrimStart('\', '/').Replace('\', '/')
            if ($rel -notlike 'certs/*') { return $true }
            $hasPrivate = (Get-Content -LiteralPath $_.FullName -TotalCount 40 -ErrorAction SilentlyContinue |
                Select-String -Pattern 'PRIVATE KEY' -Quiet)
            if ($hasPrivate) { return $true }
            return $false
        }
        return $false
    } |
    ForEach-Object { $problems.Add("不应打包的敏感文件：" + $_.FullName.Substring($root.Length).TrimStart('\', '/')) }

# 2b) 不能带旧入口（它会把请求体里的 config 透传给 LiuyaoAgent，等于开一个换网关的口子）。
#     按 agent*.php 匹配，改名副本（agent.old.php / agent.bak.php）也能拦住；
#     agent-config* 属于配置文件，由规则 1 单独处理。
Get-ChildItem -LiteralPath $root -Recurse -File -Force -ErrorAction SilentlyContinue |
    Where-Object { $_.Name -like 'agent*.php' -and $_.Name -notlike 'agent-config*' } |
    ForEach-Object { $problems.Add("不应打包的旧入口：" + $_.FullName.Substring($root.Length).TrimStart('\', '/')) }

# 3) 必需文件
foreach ($rel in $Require) {
    $full = Join-Path $root $rel
    if (-not (Test-Path -LiteralPath $full -PathType Leaf)) {
        $problems.Add("缺少必需文件：$rel")
    }
}

# 4) 疑似密钥扫描（含打包产物里的 php / js / txt）
$scan = Join-Path $PSScriptRoot 'scan-secrets.ps1'
if (Test-Path -LiteralPath $scan) {
    $output = & pwsh -NoProfile -File $scan -Path $root 2>&1
    if ($LASTEXITCODE -ne 0) {
        $problems.Add('部署包里扫到疑似密钥，见上面的 [HIT] 行')
        foreach ($line in $output) {
            if ($line -like '*[HIT]*') { Write-Output $line }
        }
    }
} else {
    Write-Output '[warn] 没找到 tools/scan-secrets.ps1，跳过密钥扫描'
}

if ($problems.Count -gt 0) {
    foreach ($p in $problems) { Write-Output "[FAIL] $p" }
    Write-Output "部署包校验失败，共 $($problems.Count) 项。"
    exit 1
}

Write-Output "部署包校验通过：$root"
exit 0
