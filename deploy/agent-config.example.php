<?php

/**
 * 服务端模型配置模板。
 *
 * 用法：复制成 agent-config.local.php，然后二选一：
 *   1) 放到站点根目录的**上一级**（LlmProxy 会自动找）；或
 *   2) 放到任意位置，用环境变量 LIUYAO_CONFIG_FILE 指向它。
 *
 * 不要把它放进 Web 根；确实只能放进去时，.htaccess 会拒绝直接访问，
 * 上线后必须验证 /agent-config.local.php 返回 403/404。
 * 这个文件本身不要提交、不要打进任何分享出去的压缩包。
 */

return [
    'base_url' => 'https://your-gateway.example.com/magpie/v1',
    'model' => 'your-model-name',
    'api_key' => 'CHANGE_ME',
    'reasoning_effort' => 'max',
    'max_tokens' => 0, // 0 = 用服务端默认上限（4096，硬顶 8192）
    'temperature' => 0.3, // 可选，缺省 0.3；只影响上游采样，不影响确定性管线
    // 'ca_bundle' => '/home/USER/certs/cacert.pem', // 可选；缺省用 Web 根下的 certs/cacert.pem
];
