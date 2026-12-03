<?php

namespace LiuYao\Security;

/**
 * JSON 文件后端：一个键一个 `$dir/<name>.json`，与原实现完全一致。
 *
 * 保留它的理由不是"以后还会用"，而是回退路径：老主机可能没有 pdo_sqlite、
 * `data/` 可能落在只读挂载上，或者线上突然出问题需要一条不改代码就能切回去的路
 * （`LIUYAO_QUOTA_BACKEND=file`）。
 */
final class JsonQuotaStore implements QuotaStore
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
        Storage::ensureDir($dir);
    }

    public function backend(): string
    {
        return 'file';
    }

    public function read(string $name): ?array
    {
        $file = $this->file($name);
        if (!is_file($file)) {
            return [];
        }
        // Storage::readJson 在文件读不出来时返回 null，正好对应"损坏"
        return Storage::readJson($file);
    }

    public function update(string $name, callable $mutator, bool $failOnCorrupt = false): ?array
    {
        try {
            return Storage::updateJson($this->file($name), $mutator, $failOnCorrupt);
        } catch (\Throwable $e) {
            // 与 SQLite 后端对齐：mutator 出错也走"返回 null"，调用方只需处理一种失败形态
            error_log('liuyao: 配额计数更新失败（' . basename($this->file($name)) . '）：' . $e->getMessage());
            return null;
        }
    }

    /**
     * 多个键的"读-改-写"。
     *
     * 已知取舍（**这里没有真事务**）：锁内是"先全部读出来 → 改 → 再逐个写回"，
     * 万一写到第二个键时才失败（磁盘满、文件被外部删掉），第一个键已经落盘，
     * 结果是 IP 与全局计数不一致。这与迁库前的行为一致——原来也是先写 IP 再写
     * global，第二个失败就留下偏差。真正需要原子性的路径请用 SQLite 后端；
     * 这里只保证"失败一定返回 null"，不假装原子。
     *
     * @param string[] $names
     */
    public function updateMany(array $names, callable $mutator, bool $failOnCorrupt = false): ?array
    {
        $names = array_values(array_unique($names));
        if ($names === []) {
            return null;
        }

        $lock = $this->acquireLock();
        if ($lock === null) {
            return null;
        }
        try {
            $current = [];
            foreach ($names as $name) {
                $file = $this->file($name);
                if (!is_file($file)) {
                    $current[$name] = [];
                    continue;
                }
                $decoded = json_decode((string)@file_get_contents($file), true);
                if (!is_array($decoded)) {
                    if ($failOnCorrupt) {
                        error_log('liuyao: 配额载荷损坏，按失败处理（' . basename($file) . '）');
                        return null;
                    }
                    $decoded = [];
                }
                $current[$name] = $decoded;
            }

            try {
                $next = $mutator($current);
            } catch (\Throwable $e) {
                // 与 SQLite 后端对齐：mutator 抛异常一律回 null（此前后端行为不一致）
                error_log('liuyao: 配额批量更新失败：' . $e->getMessage());
                return null;
            }
            if (!is_array($next)) {
                error_log('liuyao: 配额批量更新返回了非数组，已放弃');
                return null;
            }
            $expected = $names;
            $actual = array_keys($next);
            sort($expected);
            sort($actual);
            if ($expected !== $actual) {
                error_log('liuyao: 配额批量更新返回的键集合不一致，已放弃');
                return null;
            }

            foreach ($names as $name) {
                if (!is_array($next[$name])) {
                    error_log('liuyao: 配额批量更新的载荷不是数组（' . $name . '），已放弃');
                    return null;
                }
                // 没变化的键不重写：预算被拒时不该凭空造出一份计数文件
                if ($next[$name] === $current[$name]) {
                    continue;
                }
                if (!Storage::writeJson($this->file($name), $next[$name])) {
                    error_log('liuyao: 配额计数写入失败：' . basename($this->file($name)));
                    return null;
                }
            }
            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * 预算操作专用锁：IP 与全局两个计数必须在同一临界区里判断+累加。
     *
     * 20 路并发实测：直接 fopen($path, 'c') + flock 会偶发失败（约 1/20，8/8 的
     * 失败样本都是 fopen 返回 false；'c' 本身不截断文件，不是"撞上截断层"）。
     * 原实现里 reserveBudget 随即 fail-closed 回 STORAGE_UNAVAILABLE，生产上表现为
     * 正常请求偶发 503，不能接受。
     *
     * 这里做有限重试：4 次尝试之间最多等 3+6+9 = 18ms（不是 30ms）；重试耗尽后
     * **仍然返回 null**，保持 fail-closed，不把"拿不到锁"当成放行。这点额外开销
     * 相对一次 LLM 请求可以忽略。
     */
    private function acquireLock()
    {
        Storage::ensureDir($this->dir);
        $path = $this->dir . DIRECTORY_SEPARATOR . 'budget.lock';
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $lock = @fopen($path, 'c');
            if ($lock) {
                if (flock($lock, LOCK_EX)) {
                    return $lock;
                }
                fclose($lock);
            }
            if ($attempt < 3) {
                usleep(3000 * ($attempt + 1));
            }
        }
        return null;
    }

    private function file(string $name): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $name . '.json';
    }
}
