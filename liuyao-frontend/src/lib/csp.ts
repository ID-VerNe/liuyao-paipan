/**
 * 首页 CSP 的唯一真源。
 *
 * 为什么用 meta 而不是响应头：首页 HTML 由宿主机的前置 nginx 直接返回，请求根本
 * 到不了我们的 PHP 和 .htaccess，所以 Header 那一套对 `/` 无效（见 issue #45）。
 * 浏览器对 meta 形式只认一部分指令，这里只用它支持的那些。
 *
 * 刻意**不写 frame-ancestors**：该指令经 meta 下发会被浏览器忽略并在控制台报警，
 * 写了等于自欺。防点击劫持必须靠响应头（见 deploy/nginx-security-headers.conf）。
 *
 * 只在 build 时注入（见 vite.config.ts）：dev server 的 HMR 走 ws://localhost，
 * 被 connect-src 'self' 一挡就废，而 dev 页面不存在"宿主机注入"的问题。
 */
export const CSP_DIRECTIVES = [
  "default-src 'self'",
  // 不留 'unsafe-inline'：注入的 <script> 正是这条要挡的目标。
  "script-src 'self'",
  // React 不发内联 style 属性，但 CSP3 下 style 属性仍受 style-src-attr 约束；
  // 现有组件里没有 style={{}}，保守留 'unsafe-inline' 以免样式在个别浏览器静默失效。
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data:",
  "font-src 'self' data:",
  "connect-src 'self'",
  "object-src 'none'",
  "base-uri 'none'",
  "form-action 'self'",
] as const;

/** 拼成尖括号里那一串（不含 <meta> 标签本身）。 */
export function cspContent(): string {
  return CSP_DIRECTIVES.join('; ');
}

/** 注入到 <head> 里的完整 meta 标签。 */
export function cspMetaTag(): string {
  return `<meta http-equiv="Content-Security-Policy" content="${cspContent()}" />`;
}

/**
 * 把 CSP meta 插进 <head> 的**最前面**。
 *
 * 为什么不是插在 `</head>` 前面：meta 下发的 CSP 只对**解析到它之后**的内容生效。
 * 插在 head 末尾意味着 Vite 注入的入口 module script 排在它前面，等于保护范围从
 * 第二个脚本才开始。插在 `<head>` 之后最保险（实际会落在 charset 之前，无影响：
 * meta CSP 的作用范围是"之后的元素/请求"，charset 不是被 CSP 约束的资源）。
 *
 * 单独抽成纯函数是为了能被单测覆盖：如果"注入"只存在于 vite.config 的插件里，
 * 把插件从 plugins 数组里删掉不会有任何测试变红——那种"配置在就绿"的测试等于没有。
 */
export function injectCspHtml(html: string): string {
  const head = /<head[^>]*>/i.exec(html);
  if (!head) return html;
  const at = head.index + head[0].length;
  return `${html.slice(0, at)}\n    ${cspMetaTag()}${html.slice(at)}`;
}
