/**
 * 宿主机（ShanHuYun 免费主机）会在每个响应末尾追加一段广告 HTML：
 *
 *   <div style="text-align:center">…<a href="http://host.coms.su/">Host Provided By ShanHuYun Free Hosting</a>…</div>
 *
 * 这段东西不由我们控制，也会出现在 /api.php 的 JSON 后面（见 issue #40）。前端能做的
 * 只有一件事：节点一出现就删掉。
 *
 * 为什么从 index.html 的内联 <script> 挪到这里：首页 CSP 是 `script-src 'self'`，
 * 内联脚本会被自己的 CSP 挡掉。要么给 CSP 开 'unsafe-inline'（等于没有 CSP），
 * 要么给内联脚本算 sha256 哈希（构建环境的换行符一变就失配，Windows CRLF / Linux LF）。
 * 独立文件走 'self'，两头都不用妥协。
 *
 * 下面的逻辑是原先内联脚本的**原样搬移**（只调整缩进），行为不变。
 */
(function () {
  const TARGET_HREF = 'http://host.coms.su/';
  const TARGET_TEXT = 'Host Provided By ShanHuYun Free Hosting';

  function isTargetLink(link) {
    return link.href === TARGET_HREF && (link.textContent || '').includes(TARGET_TEXT);
  }

  function cleanHostLink(root) {
    if (!root || root.nodeType !== 1) return false;
    if (root.matches && root.matches('a') && isTargetLink(root)) {
      if (root.parentNode) root.parentNode.removeChild(root);
      return true;
    }
    if (!root.querySelectorAll) return false;
    for (const link of root.querySelectorAll('a')) {
      if (isTargetLink(link)) {
        if (link.parentNode) link.parentNode.removeChild(link);
        return true;
      }
    }
    return false;
  }

  var observer = null;
  function observe() {
    if (observer || !window.MutationObserver || !document.body) return;
    observer = new MutationObserver(function (records) {
      for (const record of records) {
        for (const node of record.addedNodes) {
          cleanHostLink(node);
        }
      }
    });
    observer.observe(document.body, { childList: true, subtree: true });
  }

  function start() {
    cleanHostLink(document.body || document.documentElement);
    observe();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true });
  } else {
    start();
  }
})();
