<?php

namespace LiuYao\Security;

/**
 * 配额计数的存储抽象。
 *
 * 为什么要有这一层：原先每个计数维度一个 JSON 文件，靠 flock 串行化，
 * 而 `fopen(..., 'c')` 会偶发失败（#55 的根因），让正常请求 fail-closed 成 503。
 * SQLite 把"一把文件锁"换成数据库事务，抖动小得多；更重要的是，"IP + 全局"
 * 两个计数器可以在同一个事务里判断并累加，不用再靠额外的 budget.lock 凑临界区。
 *
 * 两个后端（SQLite / JSON 文件）必须给出**同一套语义**：
 *   - 键不存在 → 返回 []（还没计过数，不是错误）；
 *   - 键存在但解不出来 → 返回 null，调用方按 fail-closed 处理（损坏 ≠ 清零重来，
 *     否则删掉/写坏计数就等于重置限流）；
 *   - update()/updateMany() 失败一律返回 null，**绝不能**把失败当成功返回 [];
 *   - 载荷仍是 JSON：迁移只换存储介质，不动 `day` / `hour_start` / `holders` 这些业务字段，
 *     这样 Quota 里的判定逻辑一行都不用改。
 */
interface QuotaStore
{
    /**
     * 读一个键。不存在返回 []；损坏返回 null（调用方按 fail-closed 处理）。
     *
     * @return array<string,mixed>|null
     */
    public function read(string $name): ?array;

    /**
     * 读-改-写一个键；返回新数据，失败返回 null。
     *
     * @param callable(array<string,mixed>): array<string,mixed> $mutator
     * @param bool $failOnCorrupt 键存在但解不出来时返回 null（计数器必须这样）
     * @return array<string,mixed>|null
     */
    public function update(string $name, callable $mutator, bool $failOnCorrupt = false): ?array;

    /**
     * 多个键在同一临界区里读-改-写（预算的 IP + 全局两键要用它）。
     *
     * `$mutator` 收到 array<string,array>，必须返回同样键集合的数组；否则视为失败。
     *
     * @param string[] $names
     * @param callable(array<string,array<string,mixed>>): array<string,array<string,mixed>> $mutator
     * @return array<string,array<string,mixed>>|null
     */
    public function updateMany(array $names, callable $mutator, bool $failOnCorrupt = false): ?array;

    /** 当前后端名，仅用于日志/自检：'sqlite' | 'file' */
    public function backend(): string;
}
