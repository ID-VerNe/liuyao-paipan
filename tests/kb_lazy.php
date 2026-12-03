<?php
/**
 * 知识库按需加载（#44）：派生文件路径与整读回退路径必须给出**完全一样**的结果。
 *
 * 这里不测耗时——耗时依赖机器，测不准也不该进 CI。测的是"读了多少字节/文件"和
 * "两条路径结果是否逐字段相同"，都是确定性的。
 */

require_once __DIR__ . '/../autoloader.php';

use LiuYao\Agent\KnowledgeBase;
use LiuYao\Agent\PublicToolException;

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
}

function eq($expected, $actual, string $label): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        $pass++;
        return;
    }
    $fail++;
    echo "  [FAIL] {$label}\n";
    echo '     期望: ' . var_export($expected, true) . "\n";
    echo '     实际: ' . var_export($actual, true) . "\n";
}

function rmrf(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** 把 tests/fixtures/<src> 复制到 $site/kb */
function seedSite(string $site, array $skip = [], string $src = 'kb'): void
{
    $dst = $site . '/kb';
    @mkdir($dst, 0777, true);
    foreach ((array)glob(__DIR__ . '/fixtures/' . $src . '/*.json') as $file) {
        $name = basename($file);
        if (in_array($name, $skip, true)) {
            continue;
        }
        copy($file, $dst . '/' . $name);
    }
}

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liuyao-kb-test-' . bin2hex(random_bytes(6));
@mkdir($tmpRoot, 0777, true);

try {
    echo "=== 知识库按需加载 ===\n";

    // ---------------------------------------------------------------- 派生路径
    echo "[派生文件路径]\n";
    $siteA = $tmpRoot . '/a';
    seedSite($siteA);
    KnowledgeBase::resetSharedCache();

    $kbA = new KnowledgeBase($siteA);
    $statsA = $kbA->stats();
    eq(3, $statsA['chunks'], 'stats 返回 chunk 数');
    eq(6, $statsA['terms'], 'stats 返回术语数');
    eq(['卜筮正宗', '增删卜易'], $statsA['books'], 'stats 返回书目');

    eq(['用神', '月建', '日辰', '应期', '旬空', '空亡'], $kbA->vocabulary(), '术语表来自 meta，顺序与 index 一致');

    $chunkA = $kbA->getChunk(2);
    $raw2 = json_decode((string)file_get_contents($siteA . '/kb/chunks.json'), true)[2];
    ok(is_array($chunkA), 'getChunk(2) 取到了片段');
    eq($raw2['text'], $chunkA['text'] ?? null, 'getChunk 正文与整读一致');
    eq($raw2['book'], $chunkA['book'] ?? null, 'getChunk 书名与整读一致');
    eq($raw2['section'], $chunkA['section'] ?? null, 'getChunk 章节与整读一致');
    ok($kbA->getChunk(999) === null, '不存在的 id 返回 null');

    $searchA = $kbA->search(['用神', '月建', '日辰'], 8, 2);
    ok(count($searchA) > 0, '派生路径能检索到结果');
    $idsA = array_column($searchA, 'id');
    eq(true, in_array(1, $idsA, true) || in_array(3, $idsA, true), '派生路径命中了含「用神」的片段');

    // ---------------------------------------------------------------- 回退路径
    echo "[缺少派生文件时回退]\n";
    $siteB = $tmpRoot . '/b';
    seedSite($siteB, ['meta.json', 'offsets.json']);
    KnowledgeBase::resetSharedCache();

    $kbB = new KnowledgeBase($siteB);
    eq($statsA['chunks'], $kbB->stats()['chunks'], '回退路径 stats 一致');
    eq($kbA->vocabulary(), $kbB->vocabulary(), '回退路径术语表一致');
    eq($chunkA, $kbB->getChunk(2), '回退路径 getChunk 一致');
    eq($searchA, $kbB->search(['用神', '月建', '日辰'], 8, 2), '回退路径 search 逐字段一致');

    // 只有 meta、没有 offsets（或反过来）也必须走回退，不能半条腿
    $siteC = $tmpRoot . '/c';
    seedSite($siteC, ['offsets.json']);
    KnowledgeBase::resetSharedCache();
    $kbC = new KnowledgeBase($siteC);
    eq($searchA, $kbC->search(['用神', '月建', '日辰'], 8, 2), '只有 meta 缺 offsets 时结果仍一致');

    $siteD = $tmpRoot . '/d';
    seedSite($siteD, ['meta.json']);
    KnowledgeBase::resetSharedCache();
    $kbD = new KnowledgeBase($siteD);
    eq($searchA, $kbD->search(['用神', '月建', '日辰'], 8, 2), '只有 offsets 缺 meta 时结果仍一致');

    // ---------------------------------------------------------------- stats 真解耦
    echo "[stats 不再解析正文]\n";
    $siteE = $tmpRoot . '/e';
    seedSite($siteE);
    // 正文换成 2 字节的空数组：只要 stats 还去读它，chunk 数就会变成 0
    file_put_contents($siteE . '/kb/chunks.json', '[]');
    KnowledgeBase::resetSharedCache();
    $kbE = new KnowledgeBase($siteE);
    $statsE = $kbE->stats();
    eq(3, $statsE['chunks'], 'chunks.json 被换成空数组后 stats 仍报 3（只读 manifest）');
    eq(6, $statsE['terms'], 'terms 也来自 manifest');
    eq(6, count($kbE->vocabulary()), 'vocabulary 不依赖 chunks.json');

    // ---------------------------------------------------------------- 进程内缓存
    echo "[进程内共享缓存]\n";
    $siteF = $tmpRoot . '/f';
    seedSite($siteF);
    KnowledgeBase::resetSharedCache();
    $first = new KnowledgeBase($siteF);
    $first->stats();
    $first->vocabulary();
    $afterFirst = KnowledgeBase::readCount();
    ok($afterFirst > 0, '第一次构造确实读了文件');
    $second = new KnowledgeBase($siteF);
    $second->stats();
    $second->vocabulary();
    eq($afterFirst, KnowledgeBase::readCount(), '同一请求内第二个实例不再重复解析（ToolService 一次调用会 new 两次）');
    KnowledgeBase::resetSharedCache();
    (new KnowledgeBase($siteF))->stats();
    eq(1, KnowledgeBase::readCount(), 'reset 之后重新读取，且 stats 只读 1 个文件');

    // ---------------------------------------------------------------- 边界
    echo "[异常与边界]\n";
    $siteG = $tmpRoot . '/g';
    seedSite($siteG, ['index.json']);
    KnowledgeBase::resetSharedCache();
    $threw = '';
    try {
        (new KnowledgeBase($siteG))->stats();
    } catch (PublicToolException $e) {
        $threw = $e->errorCode;
    }
    eq('KB_NOT_BUILT', $threw, '缺 index.json 时抛 KB_NOT_BUILT');

    $siteH = $tmpRoot . '/h';
    seedSite($siteH);
    $full = (string)file_get_contents($siteH . '/kb/chunks.json');
    file_put_contents($siteH . '/kb/chunks.json', substr($full, 0, (int)(strlen($full) / 2)));
    KnowledgeBase::resetSharedCache();
    $kbH = new KnowledgeBase($siteH);
    ok($kbH->getChunk(3) === null, '正文被截断时取不到返回 null，不吐半截 JSON');

    // 生成的 offsets 必须和真实字节对得上：逐条比对每个 id
    echo "[offsets 与字节一致]\n";
    $siteI = $tmpRoot . '/i';
    seedSite($siteI);
    KnowledgeBase::resetSharedCache();
    $kbI = new KnowledgeBase($siteI);
    $allI = json_decode((string)file_get_contents($siteI . '/kb/chunks.json'), true);
    $mismatch = [];
    foreach (array_keys($allI) as $id) {
        $got = $kbI->getChunk((int)$id);
        if ($got === null || $got['text'] !== ($allI[$id]['text'] ?? null) || $got['book'] !== ($allI[$id]['book'] ?? null)) {
            $mismatch[] = $id;
        }
    }
    eq([], $mismatch, '全部 id 的偏移切片都与整读结果一致');

    // ---------------------------------------------------------------- 数组形态（生产形态）
    // 真实 kb/ 的 chunks.json 是「对象数组」，而 tests/fixtures/kb 是「id → 对象」。
    // 两条分支都要在 CI 上跑到，不能只靠"有 kb/ 才跑"的真实库那一块。
    echo "[数组形态 chunks.json]\n";
    $siteK = $tmpRoot . '/k';
    seedSite($siteK, [], 'kb-array');
    KnowledgeBase::resetSharedCache();
    $kbK = new KnowledgeBase($siteK);
    eq(3, $kbK->stats()['chunks'], '数组形态 stats 计数正确');
    $arrAll = json_decode((string)file_get_contents($siteK . '/kb/chunks.json'), true);
    $arrBad = [];
    foreach (array_keys($arrAll) as $id) {
        $got = $kbK->getChunk((int)$id);
        if (!is_array($got) || $got['text'] !== ($arrAll[$id]['text'] ?? null)) {
            $arrBad[] = $id;
        }
    }
    eq([], $arrBad, '数组形态下每个 id 的偏移切片都与整读一致');
    $arrSearch = $kbK->search(['用神', '月建'], 8, 2);
    ok(count($arrSearch) > 0, '数组形态能检索到结果');

    $siteL = $tmpRoot . '/l';
    seedSite($siteL, ['meta.json', 'offsets.json'], 'kb-array');
    KnowledgeBase::resetSharedCache();
    eq($arrSearch, (new KnowledgeBase($siteL))->search(['用神', '月建'], 8, 2), '数组形态两条路径结果一致');

    // ---------------------------------------------------------------- 失步与不对称
    echo "[派生文件失步 / book 缺失]\n";
    // 指纹对不上：模拟"chunks 更新了但 shard 没重跑"。
    // 必须用**会移动偏移**的改动（前面插一个空格），只改长度不变位置的话旧 offsets
    // 照样读得对，测试会变成假绿。
    $siteM = $tmpRoot . '/m';
    seedSite($siteM);
    $rawM = (string)file_get_contents($siteM . '/kb/chunks.json');
    file_put_contents($siteM . '/kb/chunks.json', ' ' . $rawM);
    KnowledgeBase::resetSharedCache();
    $kbM = new KnowledgeBase($siteM);
    $staleSearch = $kbM->search(['用神', '月建', '日辰'], 8, 2);
    eq($searchA, $staleSearch, 'chunks 变了但派生文件没重跑时，回退整读，结果仍与基线一致');
    eq(3, $kbM->stats()['chunks'], '失步时 stats 仍可用');

    // bookOf 缺一条：不能因此少返回一条。
    // 用只命中该 id 的词（fixture 里「应期」只有 id=2），否则那个 id 本来就不在候选里，
    // 删掉它的 bookOf 也不会有任何影响，测试就成了空跑。
    $siteN = $tmpRoot . '/n';
    seedSite($siteN);
    $expectN = array_column((new KnowledgeBase($siteN))->search(['应期'], 8, 2), 'id');
    ok(in_array(2, $expectN, true), '基线：「应期」命中 id=2');
    $metaN = json_decode((string)file_get_contents($siteN . '/kb/meta.json'), true);
    unset($metaN['bookOf']['2']);
    file_put_contents($siteN . '/kb/meta.json', json_encode($metaN, JSON_UNESCAPED_UNICODE));
    KnowledgeBase::resetSharedCache();
    $idsN = array_column((new KnowledgeBase($siteN))->search(['应期'], 8, 2), 'id');
    eq($expectN, $idsN, 'meta.bookOf 缺某条时回退读正文，不因此少返回一条');

    // 偏移与文件对不上（指纹只比字节数，重建后大小恰好相同时会漏过）。
    // 期望：不是静默返回空/错，而是回退整读、结果正确、并且留下日志。
    $siteP = $tmpRoot . '/p';
    seedSite($siteP);
    $offsP = json_decode((string)file_get_contents($siteP . '/kb/offsets.json'), true);
    // 动 id=1：它在下面那组检索词的结果里，能同时验证"检索不会静默变空"
    $offsP['chunks']['1'][0] += 1;   // 起点挪 1 字节，切片必然不是合法 JSON
    file_put_contents($siteP . '/kb/offsets.json', json_encode($offsP));
    $logFile = $tmpRoot . '/php-error.log';
    @unlink($logFile);
    $prevLog = ini_set('error_log', $logFile);
    KnowledgeBase::resetSharedCache();
    $kbP = new KnowledgeBase($siteP);
    $raw1 = json_decode((string)file_get_contents($siteP . '/kb/chunks.json'), true)[1];
    $got1 = $kbP->getChunk(1);
    eq($raw1['text'], $got1['text'] ?? null, '偏移坏了但指纹对得上时，整读兜底拿到正确正文');
    $searchP = $kbP->search(['用神', '月建', '日辰'], 8, 2);
    eq(array_column($searchA, 'id'), array_column($searchP, 'id'), '偏移坏了时检索结果仍与基线一致，不是静默变空');
    ok(is_file($logFile) && str_contains((string)file_get_contents($logFile), 'kb 派生偏移不可用'), '偏移失效会写一条日志，不是完全无声');
    if ($prevLog !== false) {
        ini_set('error_log', $prevLog);
    }

    // chunk 缺 book 字段：两条路径都要给「未知」，不能一条给 ''、一条给「未知」
    $allO = json_decode((string)file_get_contents(__DIR__ . '/fixtures/kb/chunks.json'), true);
    foreach ($allO as $k => $c) {
        unset($allO[$k]['book']);
    }
    $withMeta = $tmpRoot . '/o1';
    seedSite($withMeta);
    file_put_contents($withMeta . '/kb/chunks.json', json_encode($allO, JSON_UNESCAPED_UNICODE));
    KnowledgeBase::resetSharedCache();
    $booksMeta = array_column((new KnowledgeBase($withMeta))->search(['用神'], 8, 2), 'book');

    $noMeta = $tmpRoot . '/o2';
    seedSite($noMeta, ['meta.json', 'offsets.json']);
    file_put_contents($noMeta . '/kb/chunks.json', json_encode($allO, JSON_UNESCAPED_UNICODE));
    KnowledgeBase::resetSharedCache();
    $booksPlain = array_column((new KnowledgeBase($noMeta))->search(['用神'], 8, 2), 'book');

    eq(['未知'], array_values(array_unique($booksMeta)), '派生路径：chunk 缺 book 时书名给「未知」');
    eq($booksPlain, $booksMeta, 'chunk 缺 book 时两条路径书名一致');

    // ---------------------------------------------------------------- 真实知识库
    // kb/ 是 gitignore 的构建产物，CI 上不存在就跳过；本机会跑，用的是全量 3593 条。
    echo "[真实知识库（有 kb/ 才跑）]\n";
    $real = dirname(__DIR__) . '/kb';
    if (!is_file($real . '/chunks.json') || !is_file($real . '/meta.json') || !is_file($real . '/offsets.json')) {
        echo "  [SKIP] 仓库里没有 kb/meta.json + kb/offsets.json\n";
    } else {
        $terms = [
            ['用神', '月建', '日辰'],
            ['旬空', '月破', '应期'],
            ['伏神', '飞神', '伏藏'],
            ['官鬼', '妻财', '父母', '兄弟', '子孙'],
            ['回头生', '回头克', '动爻', '变爻'],
            ['六神', '青龙', '白虎', '玄武', '腾蛇', '勾陈', '朱雀'],
            ['用神'],
            ['不存在的词'],
        ];

        KnowledgeBase::resetSharedCache();
        $bytes0 = KnowledgeBase::bytesRead();
        $realStats = (new KnowledgeBase(dirname(__DIR__)))->stats();
        $statsBytes = KnowledgeBase::bytesRead() - $bytes0;
        eq(3593, $realStats['chunks'], '真实库 chunk 数');
        ok($statsBytes < 8 * 1024, "真实库 stats 读入 {$statsBytes} B（应 < 8KB，整读是 6MB）");

        KnowledgeBase::resetSharedCache();
        $bytes1 = KnowledgeBase::bytesRead();
        $realSearch = (new KnowledgeBase(dirname(__DIR__)))->search($terms[0], 8, 2);
        $searchBytes = KnowledgeBase::bytesRead() - $bytes1;
        ok(count($realSearch) > 0, '真实库检索有结果');
        ok($searchBytes < 600 * 1024, "真实库 search 读入 {$searchBytes} B（应 < 600KB，整读是 6MB）");

        KnowledgeBase::resetSharedCache();
        $bytes2 = KnowledgeBase::bytesRead();
        $one = (new KnowledgeBase(dirname(__DIR__)))->getChunk(0);
        $chunkBytes = KnowledgeBase::bytesRead() - $bytes2;
        ok($one !== null && $one['text'] !== '', '真实库能按偏移取到第 0 条正文');
        // 首次取正文会顺带读一次 offsets.json（约 75KB，之后同请求复用），再加那一条正文
        ok($chunkBytes < 128 * 1024, "真实库 getChunk 读入 {$chunkBytes} B（应 < 128KB：offsets 一次 + 单条正文）");
        echo "  · stats {$statsBytes} B / search {$searchBytes} B / getChunk {$chunkBytes} B（整读一次是 6,077,219 B）\n";

        // 等价性：派生路径 vs 整读回退路径，逐项对照真实数据
        $siteR = $tmpRoot . '/real';
        @mkdir($siteR . '/kb', 0777, true);
        foreach (['chunks.json', 'index.json', 'manifest.json'] as $f) {
            copy($real . '/' . $f, $siteR . '/kb/' . $f);
        }
        KnowledgeBase::resetSharedCache();
        $kbFallback = new KnowledgeBase($siteR);
        $diff = [];
        foreach ($terms as $ti => $set) {
            $a = (new KnowledgeBase(dirname(__DIR__)))->search($set, 8, 2);
            $b = $kbFallback->search($set, 8, 2);
            if ($a !== $b) {
                $diff[] = $ti;
            }
        }
        eq([], $diff, '真实数据上 8 组检索词，派生路径与整读回退结果完全一致');

        $idDiff = [];
        foreach ([0, 1, 100, 1796, 3592] as $id) {
            $a = (new KnowledgeBase(dirname(__DIR__)))->getChunk($id);
            $b = $kbFallback->getChunk($id);
            if ($a !== $b) {
                $idDiff[] = $id;
            }
        }
        eq([], $idDiff, '真实数据上抽样 id 的两条路径结果一致');
        rmrf($siteR);
    }

    // ---------------------------------------------------------------- 构建幂等
    echo "[构建幂等]\n";
    $node = trim((string)shell_exec('node -v 2>&1'));
    if (str_starts_with($node, 'v')) {
        $siteJ = $tmpRoot . '/j';
        seedSite($siteJ);
        $shard = escapeshellarg(__DIR__ . '/../tools/kb-shard.mjs');
        $dirJ = escapeshellarg($siteJ . '/kb');
        shell_exec('node ' . $shard . ' ' . $dirJ . ' 2>&1');
        $meta1 = (string)file_get_contents($siteJ . '/kb/meta.json');
        $offs1 = (string)file_get_contents($siteJ . '/kb/offsets.json');
        shell_exec('node ' . $shard . ' ' . $dirJ . ' 2>&1');
        eq($meta1, (string)file_get_contents($siteJ . '/kb/meta.json'), '重复构建 meta.json 字节一致');
        eq($offs1, (string)file_get_contents($siteJ . '/kb/offsets.json'), '重复构建 offsets.json 字节一致');
    } else {
        echo "  [SKIP] 没有 node，跳过构建幂等\n";
    }
} finally {
    KnowledgeBase::resetSharedCache();
    rmrf($tmpRoot);
}

echo "========================================\n";
echo "  通过: {$pass}\n";
echo "  失败: {$fail}\n";
echo "  总测试: " . ($pass + $fail) . "\n";
echo "========================================\n";

if ($fail > 0) {
    echo "存在失败用例。\n";
    exit(1);
}
echo "所有测试通过。\n";
