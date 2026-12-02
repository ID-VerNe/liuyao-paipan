import type { YaoDetail } from '../../types';
import Badge from '../atoms/Badge';

export interface YaoTableProps {
  readonly yaos: readonly YaoDetail[];
}

const TABLE_HEADERS = ['爻位', '世应', '动静', '爻象', '六神', '地支', '五行', '六亲', '自坐长生', '伏神'] as const;

export default function YaoTable({ yaos }: YaoTableProps) {
  return (
    <section className="bg-card rounded-xl border border-border overflow-hidden shadow-sm">
      <div className="overflow-x-auto">
        <table className="w-full text-left text-sm">
          <thead>
            <tr className="bg-background border-b border-border">
              {TABLE_HEADERS.map((h) => (
                <th key={h} className="px-2 py-4 font-bold text-primary text-center">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-border/30">
            {yaos.map((yao, i) => (
              <tr key={yao.position} className={`${i % 2 === 0 ? 'bg-card' : 'bg-background/30'} ${yao.isMoving ? 'bg-dong-bg' : ''}`}>
                <td className={`px-2 py-4 text-center ${yao.isMoving ? 'font-bold' : ''}`}>{yao.position}</td>
                <td className="px-2 py-4 text-center">
                  {yao.shiYing === '--' ? '--' : <Badge text={yao.shiYing} variant={yao.shiYing === '世' ? 'shi' : 'ying'} />}
                </td>
                <td className="px-2 py-4 text-center">
                  <Badge text={yao.isMoving ? '变' : '静'} variant={yao.isMoving ? 'dong' : 'jing'} />
                </td>
                <td className="px-2 py-4 font-bold text-xl text-center">{yao.symbol}</td>
                <td className={`px-2 py-4 text-center ${yao.isMoving ? 'font-bold' : ''}`}>{yao.animal}</td>
                <td className="px-2 py-4 text-center">{yao.dizhi}</td>
                <td className="px-2 py-4 text-center">{yao.wuxing}</td>
                <td className="px-2 py-4 text-center">{yao.liuqin}</td>
                <td className="px-2 py-4 text-center">{yao.shiErGong}</td>
                <td className={`px-2 py-4 text-center ${yao.fushen !== '--' ? 'text-primary font-bold' : 'text-gray-400'}`}>{yao.fushen}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}