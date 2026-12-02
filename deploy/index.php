<?php
// 兼容旧站点根目录：如果主机仍优先执行 index.php，就跳到静态首页。
header_remove('X-Powered-By');
header('Location: /index.html', true, 302);
exit;
