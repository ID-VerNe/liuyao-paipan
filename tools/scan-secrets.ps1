#requires -Version 7.0
<#
  扫描疑似密钥 / 私钥 / 硬编码凭据。

  用法：
    pwsh -File tools/scan-secrets.ps1                      # 扫仓库里所有被 git 跟踪的文件
    pwsh -File tools/scan-secrets.ps1 -Path deploy/public_html
    pwsh -File tools/scan-secrets.ps1 -Path a.php,b.md

  命中时退出码 1，并把 file:line 与命中的规则名打出来（不打印命中的值本身）。
  只用于提交前/打包前的自检，不是密钥管理方案，也不能证明“没有密钥”。
  注意：显式 `-Path <文件>` 表示“我就是要扫这个文件”，会跳过锁文件/二进制扩展名/豁免目录的判断
  （所以显式扫 pnpm-lock.yaml 会出一堆完整性哈希的误报）；不带 -Path 的默认目录遍历才走豁免。
#>
param(
    [string[]]$Path = @(),
    [string]$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path,
    [string[]]$Allowlist = @(
        'sk-dummy-e2e-key',      # 端到端测试用的 dummy key
        'e2e-secret-',           # 端到端测试的固定会话密钥
        'e2e-tools-secret-',
        'dummy',
        'CHANGE_ME',
        'FILEKEY',
        'example.com',
        'your-gateway',
        'your-model'
    ),
    [switch]$Quiet
)

$ErrorActionPreference = 'Stop'

# 规则分两类：
#   - 纯 Pattern：命中即报；
#   - 带 Entropy / Classes 阈值：正则先粗筛，再算香农熵与字符类别，避免把普通文本
#     （长 URL、全小写 hex、中文）当成密钥。宁可少报，也不要让人习惯性忽略误报。
$rules = @(
    @{ Name = 'sk- 前缀密钥';        Regex = 'sk-[A-Za-z0-9_\-]{16,}' },
    @{ Name = 'AWS access key';      Regex = 'AKIA[0-9A-Z]{16}' },
    # 头部形态很多：RSA / EC / OPENSSH / DSA / PGP / ENCRYPTED(PKCS#8 加密私钥) / 无前缀
    @{ Name = '私钥块';              Regex = '-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-----' },
    @{ Name = '硬编码 api_key 赋值'; Regex = '(?i)api[_-]?key["'']?\s*(?:=>|=|:)\s*["'']?[A-Za-z0-9_\-\.]{12,}' },
    @{ Name = 'JSON 里的密钥字段';   Regex = '(?i)"(?:api[_-]?key|secret|token|password|passwd|credential)"\s*:\s*"[^"]{12,}"' },
    @{ Name = 'env 风格密钥赋值';    Regex = '(?im)^\s*(?:export\s+)?[A-Z0-9_]*(?:APIKEY|API_KEY|SECRET|_TOKEN|PASSWORD|PASSWD|CREDENTIAL|KEY)\s*=\s*["'']?[A-Za-z0-9_\-\.\+/]{20,}["'']?\s*$' },
    @{ Name = '通用 secret/token 赋值'; Regex = '(?i)[A-Za-z0-9_\-]*(?:secret|token|passw(?:or)?d|credential)[A-Za-z0-9_\-]*["'']?\s*(?:=>|=|:)\s*["''][A-Za-z0-9_\-\.\+/]{20,}["'']' },
    @{ Name = '硬编码 Bearer token';  Regex = 'Bearer\s+[A-Za-z0-9\-_\.]{24,}' },
    # 高熵兜底：不看字段名，只看“像不像随机串”，能抓到命名不敏感的写法
    @{ Name = '高熵字符串';           Regex = '["'']([A-Za-z0-9+/_\-]{32,}={0,2})["'']'; Entropy = 3.5; Classes = 3 },
    @{ Name = 'Base64 密钥块';        Regex = '(?:[A-Za-z0-9+/]{40,}={0,2})'; Entropy = 4.0; Classes = 3 }
)

$skipExt = @(
    '.png', '.jpg', '.jpeg', '.gif', '.ico', '.webp', '.bmp',
    '.zip', '.gz', '.tar', '.7z', '.rar',
    '.woff', '.woff2', '.ttf', '.eot', '.otf',
    '.pdf', '.xlsx', '.docx', '.pptx', '.mp4', '.mp3', '.wav'
)
# 证书文件本质是大段 base64：只关掉“高熵 / base64”这两条会满天飞的规则，
# 私钥块、sk-、api_key 这些仍然照扫（certs/cacert.pem 里混进私钥必须能被抓到）
$certExt = @('.pem', '.crt', '.cer')
$certMutedRules = @('高熵字符串', 'Base64 密钥块')
$skipDir = @('.git', 'node_modules', 'dist', '.plan', '.sessions')
# 锁文件里全是包完整性哈希（sha512 的 base64），不是凭据；按文件名整份跳过
$skipFile = @('pnpm-lock.yaml', 'package-lock.json', 'yarn.lock', 'composer.lock')

function ShouldSkip([string]$file) {
    $name = [System.IO.Path]::GetFileName($file)
    if ($skipFile -contains $name) { return $true }
    $ext = [System.IO.Path]::GetExtension($file).ToLowerInvariant()
    if ($skipExt -contains $ext) { return $true }
    $parts = $file -split '[\\/]'
    foreach ($d in $parts) {
        if ($skipDir -contains $d) { return $true }
    }
    return $false
}

# 香农熵（按字符分布）+ 字符类别数（大写 / 小写 / 数字 / 符号）
function Measure-Secret([string]$text) {
    $len = $text.Length
    if ($len -eq 0) { return @{ Entropy = 0.0; Classes = 0 } }
    $counts = @{}
    foreach ($ch in $text.ToCharArray()) {
        $k = [string]$ch
        $counts[$k] = 1 + ($counts[$k] ?? 0)
    }
    $entropy = 0.0
    foreach ($k in $counts.Keys) {
        $p = [double]$counts[$k] / $len
        $entropy -= $p * [Math]::Log($p, 2)
    }
    $classes = 0
    if ($text -cmatch '[A-Z]') { $classes++ }
    if ($text -cmatch '[a-z]') { $classes++ }
    if ($text -match '[0-9]') { $classes++ }
    if ($text -match '[^A-Za-z0-9]') { $classes++ }
    return @{ Entropy = [Math]::Round($entropy, 2); Classes = $classes }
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

function Test-Allowlisted([string]$text) {
    foreach ($a in $Allowlist) {
        if ($text -like "*$a*") { return $true }
    }
    return $false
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
    $isCert = $certExt -contains ([System.IO.Path]::GetExtension($file).ToLowerInvariant())
    foreach ($line in $lines) {
        $lineNo++
        foreach ($rule in $rules) {
            if ($isCert -and ($certMutedRules -contains $rule.Name)) { continue }
            $m = [regex]::Matches($line, $rule.Regex)
            if ($m.Count -eq 0) { continue }
            foreach ($match in $m) {
                $text = $match.Value
                if ($rule.ContainsKey('Entropy')) {
                    # 去掉包裹的引号再算，否则引号本身会把熵抬上去
                    $sample = $text.Trim([char]'"', [char]"'")
                    $stats = Measure-Secret $sample
                    if ($stats.Entropy -lt [double]$rule.Entropy) { continue }
                    if ($rule.ContainsKey('Classes') -and $stats.Classes -lt [int]$rule.Classes) { continue }
                }
                if (Test-Allowlisted $text) { continue }
                $hits++
                Write-Output "[HIT] ${file}:${lineNo}  规则=$($rule.Name)"
            }
        }
    }
}

if ($hits -gt 0) {
    Write-Output "扫描文件 $scanned 个，命中 $hits 处。请逐条确认：真密钥要换并清理历史，误报再加白名单。"
    exit 1
}
if (-not $Quiet) {
    Write-Output "扫描文件 $scanned 个，未发现疑似密钥。"
}
exit 0
