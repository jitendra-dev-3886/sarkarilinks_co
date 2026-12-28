export default function Brand({ compact = false }: { compact?: boolean }) {
  return <span className="brand-lockup"><svg viewBox="0 0 48 48" width="40" height="40" fill="none" aria-hidden="true"><rect width="48" height="48" rx="10" fill="var(--brand, #1a365d)" /><path d="M29 13h-9a7 7 0 0 0 0 14h8a4 4 0 0 1 0 8H17" stroke="white" strokeWidth="4.25" strokeLinecap="round" /><circle cx="35" cy="12" r="4" fill="var(--accent, #ea580c)" /></svg>{!compact && <span><strong>SarkariLinks</strong><small>Govt Jobs, Results &amp; Admit Cards</small></span>}</span>;
}
