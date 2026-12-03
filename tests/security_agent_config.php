<?php
/**
 * LiuyaoAgent 配置来源的回归测试。
 *
 * 背景：旧 agent.php 会 `new LiuyaoAgent($_POST['config'])`，把请求体里的
 * base_url / api_key / model / ca_bundle 透传进来。本测试确认运行期传入的
 * 配置被彻底忽略，模型配置只来自环境变量与 agent-config.local.php。
 */

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-agent-test-' . bin2hex(random_bytes(6));
@mkdir($tmpRoot, 0700, true);

// 确保不会读到仓库里的真实配置
putenv('LIUYAO_CONFIG_FILE');
putenv('LIUYAO_LLM_BASE');
putenv('LIUYAO_LLM_MODEL');
putenv('LIUYAO_LLM_KEY');
putenv('LIUYAO_LLM_REASONING');
putenv('LIUYAO_CA_BUNDLE');

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Agent\LiuyaoAgent;
use LiuYao\Agent\LlmProxy;

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
}

function eq($expected, $actual, string $label): void
{
    global $pass, $fail;
    if ($expected == $actual) {
        $pass++;
        echo "  [PASS] {$label}\n";
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
    echo '     期望: ' . var_export($expected, true) . "\n";
    echo '     实际: ' . var_export($actual, true) . "\n";
}

/** 读私有 cfg（只读，测试用） */
function cfgOf(LiuyaoAgent $agent): array
{
    $ref = new ReflectionProperty(LiuyaoAgent::class, 'cfg');
    $ref->setAccessible(true);
    return $ref->getValue($agent);
}

// 假 key 在运行时拼装：免得这个测试文件自己被 tools/scan-secrets.ps1 命中
$evilKey = 'sk-' . 'attacker-key-0123456789';
$envKey = 'sk-' . 'dummy-env-key-0123456789';

echo "=== 运行期传入的配置必须被忽略 ===\n";
$malicious = [
    'base_url' => 'https://attacker.example.com/v1',
    'model' => 'attacker-model',
    'api_key' => $evilKey,
    'ca_bundle' => '/tmp/attacker-ca.pem',
    'temperature' => 1.9,
    'max_tokens' => 999999,
    'reasoning_effort' => 'extreme',
];
$agent = new LiuyaoAgent($malicious, $tmpRoot);
$cfg = cfgOf($agent);

eq('https://silicon.yuuverne.site/magpie/v1', $cfg['base_url'], 'base_url 不接受请求体覆盖');
eq('coarena/gpt-6-luna', $cfg['model'], 'model 不接受请求体覆盖');
eq('', $cfg['api_key'], 'api_key 不接受请求体注入');
eq('max', $cfg['reasoning_effort'], 'reasoning_effort 不接受请求体覆盖');
eq(0.3, $cfg['temperature'], 'temperature 不接受请求体覆盖');
eq(0, $cfg['max_tokens'], 'max_tokens 不接受请求体覆盖');
eq($tmpRoot . '/certs/cacert.pem', $cfg['ca_bundle'], 'ca_bundle 不接受请求体指定');
ok($agent->hasKey() === false, '只有请求体里的 key 时 hasKey 仍为 false');

echo "=== 环境变量仍然是唯一的运行期来源 ===\n";
putenv('LIUYAO_LLM_BASE=https://env-gateway.example.com/v1');
putenv('LIUYAO_LLM_MODEL=env-model');
putenv('LIUYAO_LLM_KEY=' . $envKey);
putenv('LIUYAO_CA_BUNDLE=' . $tmpRoot . '/env-ca.pem');
$agentEnv = new LiuyaoAgent($malicious, $tmpRoot);
$cfgEnv = cfgOf($agentEnv);
eq('https://env-gateway.example.com/v1', $cfgEnv['base_url'], 'env 的 base_url 生效');
eq('env-model', $cfgEnv['model'], 'env 的 model 生效');
eq($tmpRoot . '/env-ca.pem', $cfgEnv['ca_bundle'], 'env 的 ca_bundle 生效');
ok($agentEnv->hasKey() === true, 'env 的 key 生效');
ok(!str_contains($cfgEnv['api_key'], 'attacker'), 'env key 覆盖了请求体里的 key');

echo "=== 旧调用方式不致命 ===\n";
$legacy = new LiuyaoAgent($malicious);
$cfgLegacy = cfgOf($legacy);
eq('https://env-gateway.example.com/v1', $cfgLegacy['base_url'], '旧调用（单参数）仍可用且走 env');

echo "=== agent-config.local.php 仍然是文件来源 ===\n";
putenv('LIUYAO_LLM_BASE');
putenv('LIUYAO_LLM_KEY');
putenv('LIUYAO_CA_BUNDLE'); // 上一段的 env 必须清掉，否则本段断言会被环境残留影响
putenv('LIUYAO_LLM_REASONING');
file_put_contents($tmpRoot . '/agent-config.local.php', "<?php\nreturn ['base_url' => 'https://file-gateway.example.com/v1', 'api_key' => 'FILEKEY'];\n");
$agentFile = new LiuyaoAgent($malicious, $tmpRoot);
$cfgFile = cfgOf($agentFile);
eq('https://file-gateway.example.com/v1', $cfgFile['base_url'], '配置文件里的 base_url 生效');
ok($agentFile->hasKey() === true, '配置文件里的 key 生效');
ok(!str_contains($cfgFile['base_url'], 'attacker'), '配置文件优先于请求体');

echo "=== env 与配置文件对撞：env 必须赢 ===\n";
putenv('LIUYAO_LLM_BASE=https://env-wins.example.com/v1');
$agentClash = new LiuyaoAgent($malicious, $tmpRoot);
$cfgClash = cfgOf($agentClash);
eq('https://env-wins.example.com/v1', $cfgClash['base_url'], 'env 与文件同时存在时 env 的 base_url 生效');
ok(str_ends_with(str_replace('\\', '/', $cfgClash['config_file']), '/agent-config.local.php'), '记录的是实际生效的配置文件');
ok(str_contains(str_replace('\\', '/', $cfgClash['config_file']), 'liuyao-agent-test-'), '记录的文件在临时根目录里');
putenv('LIUYAO_LLM_BASE');

echo "=== LIUYAO_CONFIG_FILE 与 LlmProxy 用同一套查找链 ===\n";
$configFile = $tmpRoot . '/outside.php';
file_put_contents($configFile, "<?php\nreturn ['base_url' => 'https://config-file.example.com/v1', 'model' => 'file-model'];\n");
putenv('LIUYAO_LLM_MODEL'); // env 优先于文件，不清掉就测不到文件里的值
putenv('LIUYAO_CONFIG_FILE=' . $configFile);
$agentViaEnvFile = new LiuyaoAgent($malicious, $tmpRoot);
$cfgViaEnvFile = cfgOf($agentViaEnvFile);
$proxyViaEnvFile = new LlmProxy($tmpRoot);
$proxyCfg = (function () { return $this->cfg; })->call($proxyViaEnvFile);
eq('https://config-file.example.com/v1', $cfgViaEnvFile['base_url'], 'LIUYAO_CONFIG_FILE 对 LiuyaoAgent 生效');
eq('file-model', $cfgViaEnvFile['model'], 'LIUYAO_CONFIG_FILE 的 model 生效');
eq($configFile, $cfgViaEnvFile['config_file'], '记录实际使用的配置文件');
eq($cfgViaEnvFile['base_url'], $proxyCfg['base_url'], 'LlmProxy 与 LiuyaoAgent 解析出同一个 base_url');
eq($cfgViaEnvFile['model'], $proxyCfg['model'], 'LlmProxy 与 LiuyaoAgent 解析出同一个 model');
eq($cfgViaEnvFile['config_file'], $proxyCfg['config_file'], '两者记录同一个配置文件路径');
putenv('LIUYAO_CONFIG_FILE');

echo "=== 同一根目录下的配置文件：两边解析到同一个路径 ===\n";
// 线上最常见的形态：只有站点根目录下的 agent-config.local.php，没有 env 覆盖。
// 这时 LlmProxy（/llm.php 用）和 LiuyaoAgent 必须解析到同一个文件，否则 health 正常但解卦走错网关。
putenv('LIUYAO_CONFIG_FILE');
putenv('LIUYAO_LLM_BASE');
putenv('LIUYAO_LLM_MODEL');
putenv('LIUYAO_LLM_KEY');
file_put_contents(
    $tmpRoot . '/agent-config.local.php',
    "<?php\nreturn ['base_url' => 'https://shared-root.example.com/v1', 'model' => 'shared-model'];"
);
$agentShared = new LiuyaoAgent($malicious, $tmpRoot);
$proxyShared = new LlmProxy($tmpRoot);
$cfgShared = cfgOf($agentShared);
$proxySharedCfg = (function () { return $this->cfg; })->call($proxyShared);
eq('https://shared-root.example.com/v1', $cfgShared['base_url'], '根目录配置文件对 LiuyaoAgent 生效');
eq($cfgShared['config_file'], $proxySharedCfg['config_file'], '同一根目录时两者的 config_file 完全相同');
eq($cfgShared['base_url'], $proxySharedCfg['base_url'], '同一根目录时两者解析出同一个 base_url');
eq($cfgShared['model'], $proxySharedCfg['model'], '同一根目录时两者解析出同一个 model');
ok(str_ends_with(str_replace('\\', '/', $cfgShared['config_file']), '/agent-config.local.php'), '记录的是根目录下的实际文件');

echo "=== 根上一级目录也能被找到 ===\n";
$parentRoot = $tmpRoot . '/nested/site';
@mkdir($parentRoot, 0777, true);
file_put_contents(dirname($parentRoot) . '/agent-config.local.php', "<?php\nreturn ['base_url' => 'https://parent-dir.example.com/v1'];\n");
$agentParent = new LiuyaoAgent([], $parentRoot);
$cfgParent = cfgOf($agentParent);
eq('https://parent-dir.example.com/v1', $cfgParent['base_url'], '根上一级的配置文件生效');
@unlink(dirname($parentRoot) . '/agent-config.local.php');

echo "=== 旧入口不得回到仓库或部署包 ===\n";
$repoRoot = dirname(__DIR__);
ok(!is_file($repoRoot . '/agent.php'), '仓库根没有 agent.php');
// 递归 + 大小写不敏感 + 认 agent.php.bak 这类后缀：glob 在 Windows 下大小写敏感、
// 只扫一层、`*.php` 匹配不到 `agent.php.bak`，三种漏法都实测过。
$agentEntries = static function (string $dir): array {
    if (!is_dir($dir)) {
        return [];
    }
    $found = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $name = strtolower($file->getFilename());
        // agent-config* 是配置模板，不是入口
        if (str_starts_with($name, 'agent-config')) {
            continue;
        }
        // agent.php / agent.php.bak / agent-x.php / agent_x.php 都要抓
        if (preg_match('/^agent[\w.-]*\.php(\.[\w.-]+)?$/', $name) !== 1) {
            continue;
        }
        $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
    }
    sort($found);
    return $found;
};
ok(is_dir($repoRoot . '/deploy'), 'deploy 目录存在（否则下面的 deploy 断言会空跑）');
eq([], $agentEntries($repoRoot), '仓库根没有 agent*.php 入口');
// deploy/ 是版本控制的，必须无条件断言：把这条塞进 public_html 的存在性判断里，
// 就等于在干净 checkout（public_html 是构建产物、被 .gitignore 忽略）上静默失效。
eq([], $agentEntries($repoRoot . '/deploy'), 'deploy 目录里没有 agent*.php 入口');
if (is_dir($repoRoot . '/deploy/public_html')) {
    eq([], $agentEntries($repoRoot . '/deploy/public_html'), '部署包 public_html 里没有 agent*.php');
} else {
    echo "  [SKIP] deploy/public_html 不存在（构建产物，不随仓库分发）\n";
}

echo "========================================\n";
echo "  通过: {$pass}\n";
echo "  失败: {$fail}\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

// 清理
foreach ((array)glob($tmpRoot . '/*') as $item) {
    @unlink($item);
}
@rmdir($tmpRoot);

if ($fail > 0) {
    echo "存在失败用例。\n";
    exit(1);
}
echo "所有测试通过。\n";
exit(0);
