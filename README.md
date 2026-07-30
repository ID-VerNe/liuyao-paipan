# 六爻排盘

在线起卦工具，支持纳甲、世应、六亲、六神、伏神、月卦身、反吟伏吟、十二长生、三合局。

> **在线体验**: [https://liuyao.likesyou.org/](https://liuyao.likesyou.org/)

---

## 功能

### 核心排盘
- 三枚硬币起卦（老阳/老阴/少阳/少阴）
- 纳甲（按上下卦分配地支）
- 世应定位（八宫卦序）
- 六亲推算（宫位五行 vs 爻五行）
- 六神分配（日起青龙）
- 五行方位

### 增强功能
| 功能 | 说明 |
|------|------|
| 十二长生 | 五行十二宫状态（长生→帝旺→墓→绝等） |
| 月卦身 | 阳世从子起、阴世从午起 |
| 伏神 | 缺失六亲从本宫首卦查找 |
| 反吟伏吟 | 卦反吟、爻反吟（地支相冲）、伏吟检测 |
| 三合局 | 申子辰水局、亥卯未木局、寅午戌火局、巳酉丑金局 |

## 项目结构

```
src/
├── Application/
│   ├── LiuYaoService.php              # 编排器
│   └── Service/
│       ├── GuaConversionService.php    # 卦象转换
│       ├── NajiaService.php            # 纳甲
│       ├── WuxingService.php           # 五行、十二长生、三合局
│       ├── LiuqinService.php           # 六亲
│       ├── ShiYingService.php          # 世应
│       ├── SixAnimalService.php        # 六神
│       ├── TimeInfoService.php         # 时间干支、旬空
│       ├── FushenService.php           # 伏神
│       ├── GuaShenService.php          # 月卦身
│       └── FanFuYinService.php         # 反吟伏吟
├── Domain/
│   ├── Constants.php                   # 兼容层
│   ├── Constants/
│   │   ├── GuaConst.php                # 卦象、纳甲、八宫卦序
│   │   ├── WuxingConst.php             # 五行、六亲、十二长生、三合局
│   │   └── LiuyaoConst.php             # 爻类型、旬空、六神、卦身
│   └── Models/
│       ├── Yao.php
│       ├── Gua.php
│       └── LiuyaoResult.php
└── Utils/LunarCalendar/                # 农历计算（干支、节气、朔闰）
```

## 验证

| 套件 | 测试数 | 覆盖内容 |
|------|--------|----------|
| 单元测试 | 75 | 爻变、纳甲、世应、旬空、五行、六亲、六神、十二长生、月卦身、伏神、反吟、三合局 |
| 64卦全覆盖 | 728 | 卦名、宫位、五行、纳甲384爻、世应、4八纯卦六亲 |
| 经典案例对照 | 83 | 乾为天、坤为地、水火既济、天地否、风泽中孚（增删卜易/卜筮正宗） |

## 运行要求

- PHP 8.0+
- `mbstring` 扩展

## 快速开始

```bash
git clone https://github.com/ID-VerNe/liuyao-paipan.git
cd liuyao-paipan
php -S localhost:8000
```

浏览器打开 `http://localhost:8000` 即可使用。

运行测试：

```bash
php tests/test_cases.php
php tests/verify_64gua.php
php tests/verify_classic_cases.php
```

## License

MIT