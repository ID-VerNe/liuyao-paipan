export default function Footer() {
  return (
    <footer className="w-full py-8 border-t border-border mt-12">
      <div className="max-w-[960px] mx-auto flex flex-col items-center gap-4 text-center">
        <p className="text-sm text-text opacity-70">
          &copy; 2024 六爻排盘 - 传承易经智慧
        </p>
        <div className="flex gap-6">
          {['关于我们', '隐私协议', '联系支持'].map((item) => (
            <a key={item} href="#" className="text-sm text-text hover:underline hover:text-primary">
              {item}
            </a>
          ))}
        </div>
      </div>
    </footer>
  );
}