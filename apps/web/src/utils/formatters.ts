import type { InvoiceStatus } from '@/types/audit'

export function toNum(val: string | number | null | undefined): number {
  if (val === null || val === undefined || val === '') return 0
  const n = typeof val === 'number' ? val : Number(val)
  return Number.isFinite(n) ? n : 0
}

export function formatMoney(amount: string | number | null | undefined, currency = 'BRL'): string {
  const value = toNum(amount)
  const symbol = currency.toUpperCase() === 'USD' ? '$' : 'R$ '
  return (
    symbol +
    value.toLocaleString('en-US', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })
  )
}

export function formatUsdCost(amount: string | number | null | undefined): string {
  const value = toNum(amount)
  if (value === 0) return '$0.0000'
  if (value < 0.01) return `$${value.toFixed(4)}`
  return `$${value.toFixed(2)}`
}

export function formatCompactTokens(tokens: number): string {
  if (tokens >= 1_000_000) return `${(tokens / 1_000_000).toFixed(1)}M`
  if (tokens >= 1_000) return `${(tokens / 1_000).toFixed(1)}k`
  return `${tokens}`
}

export function formatDateTime(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('en-US', {
    month: 'short',
    day: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  })
}

export function formatTaxId(raw: string | null | undefined): string {
  if (!raw) return '—'
  const digits = raw.replace(/\D/g, '')
  if (digits.length === 14) {
    return `${digits.slice(0, 2)}.${digits.slice(2, 5)}.${digits.slice(5, 8)}/${digits.slice(8, 12)}-${digits.slice(12)}`
  }
  return raw
}

export function statusMeta(status: InvoiceStatus): {
  label: string
  tone: 'ok' | 'warn' | 'err' | 'info'
} {
  switch (status) {
    case 'auto_approved':
      return { label: 'AUTO_APPROVED', tone: 'ok' }
    case 'approved_by_human':
      return { label: 'HUMAN_APPROVED', tone: 'ok' }
    case 'needs_review':
      return { label: 'NEEDS_REVIEW', tone: 'warn' }
    case 'rejected':
      return { label: 'REJECTED', tone: 'err' }
    case 'processing':
    default:
      return { label: 'PROCESSING', tone: 'info' }
  }
}
