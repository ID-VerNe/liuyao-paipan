#requires -Version 7.0
<#
  扫描疑似密钥 / 私钥 / 硬编码凭据。

  用法：
    pwsh -File tools/scan-secrets.ps1                      # 扫仓库里所有被 git 跟踪的文件
    pwsh -File tools/scan-secrets.ps1 -Path deploy/public_html
    pwsh -File tools/scan-secrets.ps1 -Path a.php,b.md

  命中时退出码 1，并把 file:line 与命中的规则名打出来（不打印命中的值本身）。
  只用于提交前/打包前的自检，不是密钥管理方案。
#>
param(
    [string[]]$Path = @(),
    [string]$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path,
    [string[]]$Allowlist = @('sk-dummy-e2e-key'),
    [switch]$Quiet
)

$ErrorActionPreference = 'Stop'

# 规则刻意写得偏保守：宁可少报，也不要因为误报让人习惯性忽略
$rules = @(
    @{ Name = 'sk- 前缀密钥'; Regex = 'sk-[A-Za-z0-9_\-]{16,}' },
    @{ Name = 'AWS access key'; Regex = 'AKIA[0-9A-Z]{16}' },
    @{ Name = '私钥块'; Regex = '-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----' },
    @{ Name = '硬编码 api_key 赋值'; Regex = '(?i)api[_-]?key["'']?\s*(?:=>|=|:)\s*["'']?[A-Za-z0-9_\-\.]{12,}' },
    @{ Name = 'JSON 里的 api_key'; Regex = '(?i)"(?:api[_-]?key|secret|token)"\s*:\s*"[^"]{12,}"' },
    @{ Name = 'env 风格密钥赋值'; Regex = '(?im)^\s*(?:export\s+)?[A-Z0-9_]*(?:APIKEY|API_KEY|SECRET|_TOKEN|KEY)\s*=\s*["'']?[A-Za-z0-9_\-\.]{20,}["'']?\s*$' },
    @{ Name = '硬编码 Bearer token'; Regex = 'Bearer\s+[A-Za-z0-9\-_\.]{24,}' }
)

$skipExt = @(
    '.png', '.jpg', '.jpeg', '.gif', '.ico', '.webp', '.bmp',
    '.zip', '.gz', '.tar', '.7z', '.rar',
    '.woff', '.woff2', '.ttf', '.eot', '.otf',
    '.pdf', '.xlsx', '.docx', '.pptx', '.mp4', '.mp3', '.wav'
)
$skipDir = @('.git', 'node_modules', 'dist', '.plan', '.sessions')

function ShouldSkip([string]$file) {
    $ext = [System.IO.Path]::GetExtension($file).ToLowerInvariant()
    if ($skipExt -contains $ext) { return $true }
    $parts = $file -split '[\\/]'
    foreach ($d in $parts) {
        if ($skipDir -contains $d) { return $true }
    }
    return $false
}

function CollectFiles([string[]]$paths) {
    $files = [System.Collections.Generic.List[string]]::new()
    foreach ($p in $paths) {
        if (Test-Path -LiteralPath $p -PathType Container) {
            foreach ($f in (Get-ChildItem -LiteralPath $p -Recurse -File -ErrorAction SilentlyContinue)) {
                if (-not (ShouldSkip $f.FullName)) { $files.Add($f.FullName) }
            }
        } elseif (Test-Path -LiteralPath $p -PathType Leaf) {
            $files.Add((Resolve-Path -LiteralPath $p).Path)
        } else {
            # 路径写错时必须失败：静默跳过等于 CI 里跑了一次空扫描
            Write-Output "[FAIL] 路径不存在：$p（拼错了？还是被删了？）"
            exit 2
        }
    }
    return $files
}

$files = @()
if ($Path.Count -gt 0) {
    $files = CollectFiles $Path
} else {
    $root = (Resolve-Path -LiteralPath $RepoRoot).Path
    Push-Location $root
    try {
        $tracked = @(& git ls-files)
    } finally {
        Pop-Location
    }
    if ($tracked.Count -eq 0) {
        # 不回退到“全量递归”：那会把未跟踪的本地配置（真 key）也扫进来，
        # 既可能误伤，也可能让扫描器读到不该读的文件
        Write-Output '[FAIL] git ls-files 没有返回文件，请用 -Path 显式指定扫描范围'
        exit 2
    } else {
        foreach ($rel in $tracked) {
            $full = Join-Path $root $rel
            if ((Test-Path -LiteralPath $full -PathType Leaf) -and -not (ShouldSkip $full)) {
                $files += $full
            }
        }
    }
}

$hits = 0
$scanned = 0
foreach ($file in $files) {
    $scanned++
    try {
        $lines = @(Get-Content -LiteralPath $file -Encoding utf8 -ErrorAction Stop)
    } catch {
        continue
    }
    $lineNo = 0
    foreach ($line in $lines) {
        $lineNo++
        foreach ($rule in $rules) {
            $m = [regex]::Matches($line, $rule.Regex)
            if ($m.Count -eq 0) { continue }
            foreach ($match in $m) {
                $text = $match.Value
                $allowed = $false
                foreach ($a in $Allowlist) {
                    if ($text -like "*$a*") { $allowed = $true; break }
                }
                if ($allowed) { continue }
                $hits++
                Write-Output "[HIT] ${file}:${lineNo}  规则=$($rule.Name)"
            }
        }
    }
}

if ($hits -gt 0) {
    Write-Output "扫描文件 $scanned 个，命中 $hits 处。请确认没有真实密钥进入仓库/部署包。"
    exit 1
}
if (-not $Quiet) {
    Write-Output "扫描文件 $scanned 个，未发现疑似密钥。"
}
exit 0
