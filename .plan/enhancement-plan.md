# 六爻排盘软件 — 五功能增强计划

## 概述

在现有排盘功能基础上，增加五项传统六爻占断辅助功能。所有功能参考 mingyu (Brhiza) 开源库的源码实现，算法经过交叉验证。

**涉及文件**：
- `src/Domain/Constants.php` — 新增常量数据
- `src/Domain/Models/Yao.php` — 已有 `fuxin` 字段，需补充其他字段
- `src/Domain/Models/Gua.php` — 新增卦层面属性
- `src/Domain/Models/LiuyaoResult.php` — 新增结果层面属性
- `src/Application/LiuYaoService.php` — 新增计算方法
- `.plan/test_cases.php` — 追加测试用例

---

## 功能 1：伏神（伏藏）

### 依据

《增删卜易·伏神章》：“凡卦中无六亲者，以本宫首卦为伏神。”

当排盘后的六爻中缺少某一种六亲（如卦中无"父母"爻），需从本宫首卦（八纯卦）的对应爻位查找该六亲，作为"伏神"。

### 实现方案

**新增数据结构**（`Constants.php`）：

```php
// 八宫首卦名（索引0已在 BAGONG_GUA_SEQUENCE 中）
```

**新增方法**（`LiuYaoService.php`）：

```php
private function assignFushen($bengua_name, $gongwei, $yao_details)
```

逻辑：
1. 收集当前卦中已有的六亲列表
2. 遍历 `['父母', '兄弟', '妻财', '官鬼', '子孙']`，找出缺失的
3. 对每个缺失的六亲，查找本宫首卦（`BAGONG_GUA_SEQUENCE[$gongwei][0]`）的对应爻位
4. 使用本宫首卦的纳甲地支和六亲信息，填入 `$yao->fuxin`

**`LiuyaoResult` 新增字段**：

```php
/** @var array|null 伏神列表 */
public $fushen_list;
```

每项：`{六亲, 地支, 五行, 伏于何爻之下}`

### 测试用例

- 天地否（乾宫三世卦）：本卦六亲应缺某一种，验证伏神是否正确
- 乾为天（八纯）：不应有伏神

---

## 功能 2：月卦身

### 依据

《卜筮正宗》卷四：“阳世从子月起，阴世从午月起，从初数至世方真。”

月卦身是六爻占断中判断"事体"的重要参考。世爻为阳，则从子位起数，初一子、二丑、三寅...至世爻位；世爻为阴，则从午位起数，初一午、二未、三申...至世爻位。

### 实现方案

**新增常量**（`Constants.php`）：

```php
// 阳世卦身表：子丑寅卯辰巳
// 阴世卦身表：午未申酉戌亥
```

**新增方法**（`LiuYaoService.php`）：

```php
private function assignGuaShen($shi_yao_index, $yao_details)
```

逻辑：
1. 获取世爻的阴阳（`$yao_details[$shi_yao_index]->value`，1=阳，0=阴）
2. 阳世：`['子','丑','寅','卯','辰','巳'][$shi_yao_index]`
3. 阴世：`['午','未','申','酉','戌','亥'][$shi_yao_index]`
4. 在六爻中查找该地支所在的爻位

**`LiuyaoResult` 新增字段**：

```php
/** @var array|null 月卦身信息 */
public $gua_shen;
```

包含：`{地支, 六亲, 爻位}`

### 测试用例

- 乾为天（世在上爻，阳世）：卦身应巳
- 坤为地（世在上爻，阴世）：卦身应亥

---

## 功能 3：反吟伏吟检测

### 依据

《增删卜易·反吟伏吟章》：

- **卦反吟**：乾与巽、坎与离、震与兑、坤与艮相变
- **爻反吟**：变卦后对应爻位的地支逐位相冲
- **伏吟**：卦虽有动变，但变卦的纳甲地支与原卦完全相同

### 实现方案

**新增常量**（`Constants.php`）：

```php
// 反吟对卦映射
const FANYIN_TRIGRAM_PAIRS = [
    '乾' => '巽', '巽' => '乾',
    '坎' => '离', '离' => '坎',
    '震' => '兑', '兑' => '震',
    '坤' => '艮', '艮' => '坤',
];
```

**新增方法**（`LiuYaoService.php`）：

```php
private function detectFanFuYin($bengua_name, $biangua_name, $bengua_upper, $bengua_lower, $biangua_upper, $biangua_lower, $yao_details)
```

逻辑：
1. **卦反吟**：上下卦是否成对变换（乾⇄巽等）
2. **爻反吟**：变爻对应的纳甲地支是否相冲（用 `CLASH_PAIRS`）
3. **伏吟**：变卦纳甲地支是否与原卦完全相同

**`LiuyaoResult` 新增字段**：

```php
/** @var array|null 反吟伏吟信息 */
public $fanfu_yin;
```

包含：`{类型: '卦反吟'|'爻反吟'|'伏吟', 范围: '内卦'|'外卦'|'内外', 描述}`

### 测试用例

- 乾为天变巽为风（六爻全动）：卦反吟
- 乾为天变天风姤（仅初爻动）：无反吟

---

## 功能 4：十二长生

### 依据

《三命通会》卷三论五行旺相、《卜筮正宗》卷四十二宫：

五行各局长生位：
- 金长生在巳（巳酉丑）
- 木长生在亥（亥卯未）
- 火长生在寅（寅午戌）
- 水长生在申（申子辰）
- 土长生在申（水土共长生）

十二宫顺序：长生→沐浴→冠带→临官→帝旺→衰→病→死→墓→绝→胎→养

### 实现方案

**新增常量**（`Constants.php`）：

```php
// 十二长生序
const CHANGSHENG_ORDER = ['长生', '沐浴', '冠带', '临官', '帝旺', '衰', '病', '死', '墓', '绝', '胎', '养'];

// 五行长生起始地支
const WUXING_CHANGSHENG_START = [
    '金' => '巳', '木' => '亥', '火' => '寅', '水' => '申', '土' => '申',
];
```

**新增方法**（`LiuYaoService.php`）：

```php
private function assignShiErGong($wuxing, $dizhi)
```

逻辑：
1. 从五行长生起始地支数到当前地支的偏移量
2. 在 `CHANGSHENG_ORDER` 中取对应状态

**`Yao` 新增字段**：

```php
/** @var string|null 十二长生状态 */
public $shi_er_gong;
```

### 测试用例

- 乾为天初爻子水：水长生在申，子→申偏移=4→帝旺
- 乾为天二爻寅木：木长生在亥，寅→亥偏移=5→临官... 修正：寅在后，亥在前，偏移 = (寅索引2 - 亥索引11 + 12) % 12 = 3→长生

等等，让我重新算：
- 长生在亥，亥=11，寅=2，偏移 = (2-11+12)%12 = 3，CHANGSHENG_ORDER[3] = 临官

验证：木的长生在亥，地支顺序亥子丑寅卯辰巳午未申酉戌，寅在亥后第3位，对应十二长生第3位临官。正确。

---

## 功能 5：三合局检测

### 依据

《卜筮正宗》卷三《三合局章》：

三合局：申子辰合水局，亥卯未合木局，寅午戌合火局，巳酉丑合金局。

当月建或日辰为三合局中一支，且卦中有另外两支，即为三合局成。

### 实现方案

**新增常量**（`Constants.php`）：

```php
// 三合局组
const SANHE_GROUPS = [
    '申子辰水局', '亥卯未木局',
    '寅午戌火局', '巳酉丑金局',
];
```

**新增方法**（`LiuYaoService.php`）：

```php
private function detectSanhe($yao_details, $month_zhi, $day_zhi)
```

逻辑：
1. 收集所有动爻（老阳、老阴）的地支
2. 检查月建/日辰是否为三合局中的一支
3. 动爻中是否包含另外两支

**`LiuyaoResult` 新增字段**：

```php
/** @var array|null 三合局信息 */
public $sanhe_info;
```

### 测试用例

- 动爻中含申、子，日辰为辰：三合水局成

---

## 文件修改清单

### 1. `src/Domain/Constants.php`

新增常量：
- `FANYIN_TRIGRAM_PAIRS`
- `CHANGSHENG_ORDER`
- `WUXING_CHANGSHENG_START`
- `SANHE_GROUPS`
- `GUA_SHEN_YANG`（阳世卦身表）
- `GUA_SHEN_YIN`（阴世卦身表）

### 2. `src/Domain/Models/Yao.php`

已有 `$fuxin` 字段，新增：
- `$shi_er_gong`（十二长生状态）

### 3. `src/Domain/Models/Gua.php`

无变化（伏神在 Yao 层面，反吟伏吟等卦层面信息在 LiuyaoResult）

### 4. `src/Domain/Models/LiuyaoResult.php`

新增字段：
- `$fushen_list`（伏神列表）
- `$gua_shen`（月卦身）
- `$fanfu_yin`（反吟伏吟）
- `$sanhe_info`（三合局）

### 5. `src/Application/LiuYaoService.php`

新增方法（5个）：
- `assignFushen()`
- `assignGuaShen()`
- `detectFanFuYin()`
- `assignShiErGong()`
- `detectSanhe()`

在 `performLiuyaoDivination()` 末尾调用这些方法。

### 6. `.plan/test_cases.php`

追加约 20 个测试用例。

---

## 实施顺序

| 优先级 | 功能 | 工作量 | 依赖 |
|--------|------|--------|------|
| P0 | 月卦身 | 小（1 个方法 + 1 个字段） | 无 |
| P0 | 十二长生 | 小（1 个方法 + 1 个字段） | 无 |
| P0 | 伏神 | 中（1 个方法 + 数据结构） | 依赖 `BAGONG_GUA_SEQUENCE`（已有） |
| P1 | 三合局检测 | 中（1 个方法 + 判定逻辑） | 依赖动爻判定（已有） |
| P1 | 反吟伏吟检测 | 中（1 个方法 + 比对逻辑） | 依赖变卦纳甲（已有） |

P0 功能之间无依赖，可以并行实现。P1 依赖已有功能。