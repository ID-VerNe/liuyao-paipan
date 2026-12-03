import type { YaoDetail } from '../../types';
import Badge from '../atoms/Badge';

export interface YaoTableProps {
  readonly yaos: readonly YaoDetail[];
}

const TABLE_HEADERS = ['爻位', '世应', '动静', '爻象', '六神', '地支', '五行', '六亲', '日建长生', '变爻', '空破', '伏神'] as const;

function specialTags(yao: YaoDetail): readonly string[] {
  const tags: string[] = [];
  if (yao.kong) tags.push('旬空');
  if (yao.monthPo) tags.push('月破');
  if (yao.dayChong) tags.push('日冲');
  return tags;
}

function bianText(yao: YaoDetail): string {
  if (!yao.bianDizhi) return '--';
  return `${yao.bianLiuqin ?? ''}${yao.bianDizhi}${yao.bianWuxing ?? ''}`;
}

function YaoCard({ yao }: { readonly yao: YaoDetail }) {
  const moving = yao.isMoving;
  return (
    <article
      className={`rounded-card border p-4 ${
        moving
          ? 'border-primary/30 bg-dong-bg/45'
          : 'border-border bg-card'
      }`}
    >
      <div className="flex items-center justify-between gap-3">
        <div className="flex min-w-0 flex-wrap items-center gap-2">
          <h3 className="text-sm font-semibold text-text">{yao.position}</h3>
          {yao.shiYing === '--' ? null : (
            <Badge text={yao.shiYing} variant={yao.shiYing === '世' ? 'shi' : 'ying'} />
          )}
          <Badge text={moving ? '变' : '静'} variant={moving ? 'dong' : 'jing'} />
        </div>
        <div className="shrink-0 text-2xl font-semibold text-text" aria-hidden="true">
          {yao.symbol}
        </div>
      </div>

      <dl className="mt-3 grid grid-cols-4 gap-x-2 gap-y-2 text-sm">
        {[
          ['六神', yao.animal],
          ['地支', yao.dizhi],
          ['五行', yao.wuxing],
          ['六亲', yao.liuqin],
        ].map(([label, value]) => (
          <div key={label} className="min-w-0">
            <dt className="text-[11px] text-text-muted">{label}</dt>
            <dd className={`break-words font-medium ${moving ? 'text-text' : ''}`}>{value}</dd>
          </div>
        ))}
      </dl>

      <div className="mt-3 flex flex-wrap justify-between gap-x-4 gap-y-1 border-t border-border/60 pt-2 text-xs">
        <span>
          <span className="text-text-muted" title="以本爻五行对日支，仅作辅助">日建长生 </span>
          <strong className="font-semibold">{yao.shiErGong}</strong>
        </span>
        <span>
          <span className="text-text-muted">伏神 </span>
          <strong className={yao.fushen === '--' ? 'font-medium text-text-muted' : 'font-semibold text-primary'}>
            {yao.fushen}
          </strong>
        </span>
      </div>

      {(yao.bianDizhi || specialTags(yao).length > 0) && (
        <div className="mt-2 flex flex-wrap items-center gap-2 border-t border-border/60 pt-2 text-xs">
          {yao.bianDizhi && (
            <span>
              <span className="text-text-muted">变爻 </span>
              <strong className="font-semibold text-primary">{bianText(yao)}</strong>
              {yao.bianJin && <span className="ml-1 text-text-secondary">{yao.bianJin}</span>}
            </span>
          )}
          {specialTags(yao).map((tag) => (
            <span key={tag} className="rounded-md border border-amber-300 bg-amber-50 px-1.5 py-0.5 font-medium text-amber-800">
              {tag}
            </span>
          ))}
          {yao.bianKong && <span className="rounded-md border border-amber-300 bg-amber-50 px-1.5 py-0.5 font-medium text-amber-800">变爻旬空</span>}
        </div>
      )}
    </article>
  );
}

export default function YaoTable({ yaos }: YaoTableProps) {
  return (
    <section className="overflow-hidden rounded-card border border-border bg-card shadow-card">
      <div className="flex items-center justify-between border-b border-border px-4 py-3 md:hidden">
        <h2 className="text-sm font-semibold text-text">六爻详情</h2>
        <span className="text-[11px] text-text-muted">{yaos.length} 爻</span>
      </div>

      <div className="space-y-3 p-4 md:hidden">
        {yaos.map((yao) => <YaoCard key={yao.position} yao={yao} />)}
      </div>

      <div className="hidden max-w-full overflow-x-auto overscroll-x-contain md:block">
        <table className="w-full min-w-[960px] border-collapse text-left text-sm">
          <caption className="sr-only">六爻详情</caption>
          <thead>
            <tr className="border-b border-border bg-background">
              {TABLE_HEADERS.map((h, index) => (
                <th
                  key={h}
                  scope="col"
                  className={`whitespace-nowrap px-1.5 py-3 lg:px-2 text-center text-xs font-semibold text-primary ${
                    index === 0 ? 'sticky left-0 z-20 bg-background' : ''
                  }`}
                >
                  {h}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-border/30">
            {yaos.map((yao, i) => {
              const rowBg = yao.isMoving ? 'bg-dong-bg' : i % 2 === 0 ? 'bg-card' : 'bg-background/30';
              return (
                <tr key={yao.position} className={rowBg}>
                  <td className={`sticky left-0 z-10 whitespace-nowrap px-1.5 py-3 lg:px-2 text-center font-semibold ${rowBg}`}>
                    {yao.position}
                  </td>
                  <td className="px-1.5 py-3 lg:px-2 text-center">
                    {yao.shiYing === '--' ? <span className="text-text-muted">--</span> : (
                      <Badge text={yao.shiYing} variant={yao.shiYing === '世' ? 'shi' : 'ying'} />
                    )}
                  </td>
                  <td className="px-1.5 py-3 lg:px-2 text-center">
                    <Badge text={yao.isMoving ? '变' : '静'} variant={yao.isMoving ? 'dong' : 'jing'} />
                  </td>
                  <td className="px-1.5 py-3 lg:px-2 text-center text-lg font-semibold">{yao.symbol}</td>
                  <td className={`px-1.5 py-3 lg:px-2 text-center ${yao.isMoving ? 'font-semibold' : 'font-medium'}`}>{yao.animal}</td>
                  <td className="px-1.5 py-3 lg:px-2 text-center font-medium">{yao.dizhi}</td>
                  <td className="px-1.5 py-3 lg:px-2 text-center font-medium">{yao.wuxing}</td>
                  <td className="px-1.5 py-3 lg:px-2 text-center font-medium">{yao.liuqin}</td>
                  <td className="whitespace-nowrap px-1.5 py-3 lg:px-2 text-center font-medium" title="以本爻五行对日支，仅作辅助">{yao.shiErGong}</td>
                  <td className="px-1.5 py-3 lg:px-2 text-center">
                    {yao.bianDizhi ? (
                      <span className="whitespace-nowrap">
                        <span className="font-semibold text-primary">{bianText(yao)}</span>
                        {yao.bianJin && <span className="ml-1 text-xs text-text-secondary">{yao.bianJin}</span>}
                      </span>
                    ) : (
                      <span className="text-text-muted">--</span>
                    )}
                  </td>
                  <td className="px-1.5 py-3 lg:px-2 text-center">
                    {specialTags(yao).length > 0 || yao.bianKong ? (
                      <span className="flex flex-wrap items-center justify-center gap-1">
                        {specialTags(yao).map((tag) => (
                          <span key={tag} className="rounded border border-amber-300 bg-amber-50 px-1 py-0.5 text-[11px] font-medium text-amber-800">
                            {tag}
                          </span>
                        ))}
                        {yao.bianKong && (
                          <span className="rounded border border-amber-300 bg-amber-50 px-1 py-0.5 text-[11px] font-medium text-amber-800">
                            变爻旬空
                          </span>
                        )}
                      </span>
                    ) : (
                      <span className="text-text-muted">--</span>
                    )}
                  </td>
                  <td className={`px-1.5 py-3 lg:px-2 text-center ${
                    yao.fushen === '--' ? 'font-medium text-text-muted' : 'font-semibold text-primary'
                  }`}>
                    {yao.fushen}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </section>
  );
}
