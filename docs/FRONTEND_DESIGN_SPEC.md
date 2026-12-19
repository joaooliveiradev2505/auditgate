# AuditGate — Frontend Design & Context Specification (Phase 5)

Este documento define a direção visual, os tokens de design, a estrutura de telas e o mapeamento de componentes para o front-end do **AuditGate** (`Vue 3 + Pinia + Tailwind CSS`).

O foco principal do design é **conforto visual para uso prolongado** (analistas de Contas a Pagar operando o sistema o dia inteiro), combinando um **Dashboard FinOps ("Mission Control")** na Home com uma tela de **Revisão HITL estilo "GitHub PR Diff"** no detalhamento de cada fatura.

---

## 1. Referências Visuais (Mockups)

> **Nota:** Salve as 4 imagens de referência na pasta `docs/design/` com os nomes abaixo para manter a visualização ativa no repositório.

### Tema Claro — Nude / Papel Quente (Eye-Comfort Light)
Evita o branco puro (`#FFFFFF`), reduzindo o brilho excessivo em jornadas longas.

- **Home (Dashboard FinOps + Fila de Auditoria):**
  ![Home Light Mode](design/home-light.jpg)

- **Detalhamento HITL (Comparação PO vs. Fatura):**
  ![Detail Light Mode](design/detail-light.jpg)

---

### Tema Escuro — Cinza Grafite Fosco (Eye-Comfort Dark)
Evita o preto puro (`#000000`) e cores neon, usando superfícies grafite foscas e acentos dessaturados.

- **Home (Dashboard FinOps + Fila de Auditoria):**
  ![Home Dark Mode](design/home-dark.jpg)

- **Detalhamento HITL (Comparação PO vs. Fatura):**
  ![Detail Dark Mode](design/detail-dark.jpg)

---

## 2. Design Tokens (CSS Variables + Tailwind)

A troca de tema (`light` / `dark`) deve ser controlada por uma classe `.dark` na tag `<html>` (persistida no `localStorage` via Pinia/composable) utilizando variáveis CSS semânticas.

### Paleta de Cores

| Token CSS | Modo Claro (Sand `#DED4A2`) | Modo Escuro (Grafite) | Uso na Interface |
| :--- | :--- | :--- | :--- |
| `--bg-canvas` | `#DED4A2` | `#1C1E21` | Fundo principal da página (areia/pergaminho dessaturado) |
| `--bg-surface` | `#E6DEB4` | `#25282C` | Cards, tabelas, modais e headers (linho fosco, sem brilho) |
| `--bg-surface-hover` | `#D5CA94` | `#2D3136` | Hover em linhas de tabela e botões secundários |
| `--border-subtle` | `#C4B984` | `#34383E` | Bordas de cards, divisórias e inputs |
| `--text-primary` | `#282418` | `#E4E2DD` | Títulos, valores monetários e texto principal |
| `--text-muted` | `#5E563B` | `#9A968E` | Labels, subtítulos e metadados técnicos |
| `--accent-ok` | `#167A46` | `#6F9A7B` | `auto_approved`, `approved_by_human`, diff positivo |
| `--accent-ok-bg` | `rgba(22, 122, 70, 0.18)` | `rgba(111, 154, 123, 0.14)` | Fundo suave de badges e linhas aprovadas |
| `--accent-warn` | `#B85600` | `#C79A52` | `needs_review`, alertas de regra, `evidence_quote` |
| `--accent-warn-bg` | `rgba(184, 86, 0, 0.18)` | `rgba(199, 154, 82, 0.14)` | Fundo suave do bloco de citação literal |
| `--accent-err` | `#BD2420` | `#C2665E` | `rejected`, divergências críticas, diff negativo |
| `--accent-err-bg` | `rgba(189, 36, 32, 0.17)` | `rgba(194, 102, 94, 0.14)` | Fundo suave de linhas com erro/inflação |

### Tipografia e Regras de Leitura
- **UI / Texto geral:** `Inter` (ou system sans-serif).
- **Dados técnicos e financeiros:** `JetBrains Mono` (`font-mono`) para IDs de fatura (`INV-2026-0842`), números de PO (`PO-2026-0001`), chaves de idempotência, latência (`412ms`), custo (`$0.0084`) e `evidence_quote`.
- **Alinhamento numérico obrigatório:** Aplicar `tabular-nums` em todos os valores monetários, quantidades e porcentagens.

---

## 3. Arquitetura de Telas

### Tela 1: Home — Dashboard FinOps & Fila de Auditoria (`/`)
Inspirada no conceito *Mission Control*, concentra observabilidade de IA e acesso rápido às notas.

1. **Topbar:**
   - Logo **AuditGate** + versão.
   - Navegação principal: `Dashboard`, `Audit Queue` (com badge de pendentes), `Purchase Orders`, `Vendors`.
   - Busca global (`Search POs, invoices, vendors...`), toggle de tema (`Light / Dark`) e botão primário **Upload PDF** (abre modal de drag-and-drop).
2. **Faixa de KPIs FinOps (4 cards):**
   - **Protected Savings:** Valor total bloqueado em cobranças indevidas/duplicadas.
   - **Total LLM Cost:** Gasto acumulado em USD + média por fatura + barra de distribuição de provedores (`OpenAI` / `Anthropic` / `Heuristic`).
   - **Avg Latency:** Latência média em ms + P95.
   - **Fallback Rate:** % de execuções que acionaram fallback ou `fail-closed`.
3. **Seção de Gráficos (Grid 2 colunas — 65% / 35%):**
   - **Esquerda:** Gráfico dual-axis de *Cost vs. Latency* (últimos 30 dias).
   - **Direita:** Donut chart de *Audit Pipeline Breakdown* (`Auto-Approved`, `Needs Review`, `Auto-Rejected`) + selo de `100% Evidence Grounding`.
4. **Live Invoice Audit Queue (Tabela):**
   - Filtros rápidos por status (`All`, `Needs Review`, `Auto-Approved`, `Rejected`, `Human Approved`) + filtro de texto.
   - Colunas: `Invoice ID`, `Vendor`, `PO Number`, `Status` (badge + `% conf`), `Amount / PO Match`, `Audit Evidence / Discrepancy`, `Latency / Cost`.
   - Clicar em qualquer linha navega para `/invoices/:id`.

---

### Tela 2: Detalhamento — Revisão HITL (`/invoices/:id`)
Inspirada em um **GitHub PR Diff**, permite auditoria forense rápida antes da decisão humana.

1. **Header de Ação:**
   - Breadcrumb (`Invoices / INV-2026-0842 / Audit #0042`).
   - Banner central de status (`Needs Human Review`, `Confidence`, `Latency`, `Cost`).
   - Ações: **View PDF** (abre via presigned URL), **Reject Invoice** e **Approve Invoice**.
   - *Regra de negócio:* Se o status já for `approved_by_human`, exibir selo de imutabilidade e desabilitar os botões de ação.
2. **Barra de Metadados & Alerta:**
   - Resumo: `Vendor`, `PO Number`, `Invoice ID`, `Uploaded At`, `Total Variance` (`+$350.00 (+3.74%)`).
   - Alerta de regra determinística disparada (ex: *Unit price variance exceeds threshold*).
3. **Comparação Lado a Lado (Grid 50% / 50%):**
   - **Coluna Esquerda — Purchase Order (ERP):** Lista de itens contratados (`Line`, `Item & SKU`, `Qty`, `Unit Price`, `Total`) + Subtotal/Tax/Total. Itens com divergência exibem linha de referência destacada em `--accent-err-bg` (`- 5 units x $850.00 = $4,250.00`).
   - **Coluna Direita — Extracted PDF Invoice:** Itens extraídos do PDF. Itens divergentes exibem bloco em `--accent-ok-bg` ou `--accent-err-bg` com o delta calculado em `Decimal` (`UNIT PRICE INFLATION: +$70.00/unit`).
   - **Bloco de Grounding (`evidence_quote`):** Renderizado imediatamente abaixo da linha divergente com borda lateral esquerda (`border-l-2 border-[var(--accent-warn)] bg-[var(--accent-warn-bg)] font-mono text-xs`), exibindo a citação literal extraída do PDF.
4. **Footer Técnico (Auditoria e Segurança):**
   - Metadados de rastreabilidade: `Audit Run ID`, `Engine`, `LLM Provider`, `Idempotency Key`, `HMAC Verification: VALID`.

---

## 4. Integração com API (Laravel 13)

Endpoints esperados pelo front-end na Fase 5:

| Endpoint | Método | Uso no Front-end |
| :--- | :--- | :--- |
| `/api/dashboard/metrics` | `GET` | Popula KPIs FinOps, gráfico de custo/latência e breakdown |
| `/api/invoices` | `GET` | Lista paginada/filtrável para a *Live Invoice Audit Queue* |
| `/api/invoices` | `POST` | Upload de PDF (`multipart/form-data`) via modal |
| `/api/invoices/{id}` | `GET` | Carrega PO, itens extraídos, `audit_runs` e `discrepancies` para o Diff |
| `/api/invoices/{id}/review` | `POST` | Envia decisão humana (`approve` / `reject`) com justificativa opcional |

---

## 5. Estrutura Sugerida de Componentes (Vue 3)

```text
apps/web/src/
├── assets/
│   └── theme.css               # Variáveis CSS (Light Nude / Dark Grafite)
├── composables/
│   └── useTheme.ts             # Toggle e persistência do tema
├── stores/
│   ├── useDashboardStore.ts    # Métricas FinOps e gráficos
│   └── useInvoiceStore.ts      # Fila, upload, detalhe e ação HITL
├── components/
│   ├── layout/
│   │   └── TopNavbar.vue
│   ├── dashboard/
│   │   ├── FinOpsKpiCards.vue
│   │   ├── CostLatencyChart.vue
│   │   ├── PipelineDonutChart.vue
│   │   └── InvoiceQueueTable.vue
│   ├── audit/
│   │   ├── AuditHeaderActions.vue
│   │   ├── InvoiceDiffSplitView.vue
│   │   ├── EvidenceQuoteBlock.vue
│   │   └── AuditMetadataFooter.vue
│   └── modals/
│       └── UploadInvoiceModal.vue
└── views/
    ├── DashboardView.vue       # Home (/)
    └── InvoiceDetailView.vue   # Detalhamento HITL (/invoices/:id)
```