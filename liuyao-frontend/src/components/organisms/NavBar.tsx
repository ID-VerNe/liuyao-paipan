import { NAV_ITEMS } from '../../data/mockData';

export default function NavBar() {
  return (
    <header className="bg-background border-b border-border sticky top-0 z-50">
      <div className="flex justify-between items-center px-6 py-4 max-w-[960px] mx-auto w-full">
        <div className="text-2xl font-headline font-bold text-primary">六爻排盘</div>
        <nav className="hidden md:flex gap-8 items-center">
          {NAV_ITEMS.map((item) => (
            <a
              key={item.label}
              href={item.href}
              className={`font-headline font-bold text-sm cursor-pointer transition-colors ${
                item.active
                  ? 'text-primary border-b-2 border-primary pb-1'
                  : 'text-text hover:text-primary'
              }`}
            >
              {item.label}
            </a>
          ))}
        </nav>
      </div>
    </header>
  );
}