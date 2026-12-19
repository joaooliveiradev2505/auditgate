# Roadmap de Execução — AuditGate

## Fase 1: Core ERP & Banco de Dados (Laravel 13) — ✅ Concluída
- [x] Criar migrations, models e relacionamentos (`Vendor`, `PurchaseOrder`, `PurchaseOrderItem`, `Invoice`, `AuditRun`, `AuditDiscrepancy`).
- [x] Criar `ErpSeeder` realista com 10 fornecedores e 25 Pedidos de Compra variados.
- [x] Implementar endpoints internos protegidos (`VerifyInternalToken`) para o Tool Calling.
- [x] Implementar upload de NF (`POST /api/invoices`) com fila (`DispatchInvoiceAuditJob`).
- [x] Escrever suíte inicial no PHPUnit 12 (`InternalToolApiTest`, `InvoiceUploadTest`).

## Fase 2: Motor de IA & Tool Calling (Python / FastAPI) — ✅ Concluída
- [x] Estruturar projeto FastAPI com Pydantic v2 e extração de texto de PDF (`pymupdf`).
- [x] Definir schemas estritos (`ExtractedInvoice`, `AuditDiscrepancySchema`, `AuditResultSchema`).
- [x] Implementar `ErpToolClient` consultando a API interna do Laravel.
- [x] Implementar cálculos financeiros determinísticos em Python (`Decimal`) separados do LLM.

## Fase 3: Segurança, Resiliência & Observabilidade — ✅ Concluída
- [x] Assinatura e validação `HMAC-SHA256` bidirecional (`hash_equals` / `hmac.compare_digest`).
- [x] Receptor de Webhook idempotente (`POST /api/webhooks/audit-completed`) com transação e `lockForUpdate()`.
- [x] Mecanismo de fallback (`OpenAI -> Anthropic -> Heuristic`) e métricas FinOps (`tokens`, `cost_usd`, `latency_ms`).
- [x] Testes de integração simulando falhas, replays de webhook e assinatura inválida (`AuditWebhookTest`, `test_audit_pipeline.py`).

## Fase 4: Suíte de Evals & CI — ✅ Concluída
- [x] Gerador determinístico de 18 PDFs sintéticos (`evals/generate_dataset.py` + `ground_truth.json`).
- [x] Runner de Evals (`evals/run_evals.py`) medindo Schema Adherence, Recall, False Positive Rate, Evidence Grounding e Latência P95.
- [x] GitHub Actions CI rodando PHPUnit 12 + Pytest + Gate de Evals a cada push.

## Fase 4.1: Suíte de Testes de API & Segurança — ✅ Concluída
- [x] `ChaosUserAndSecurityTest`: caminho feliz, quebra intencional, erros de usuário (string no lugar de arquivo, binário renomeado, bypass de MIME, PDF de 15 MB), webhook malformado e AI Engine fora do ar (`503`).
- [x] Testes de segurança: adulteração de payload (MITM), bypass de token interno, SQL injection na Tool API e imutabilidade de `approved_by_human`.
- [x] Upload mais rígido: regra `PdfMagicBytes` (assinatura `%PDF-`) + `mimetypes:application/pdf`.
- [x] Relatório com logs capturados em `docs/API_TESTING.md`.

## Fase 4.2: Desacoplamento Cloud-Native & Resiliência de Integração — ✅ Concluída
- [x] **Object Storage (S3 / MinIO):** Disco `INVOICES_DISK` configurável no Laravel gerando **Presigned URLs** temporárias no `DispatchInvoiceAuditJob` (eliminando acoplamento de volume compartilhado entre containers).
- [x] **Download Seguro no FastAPI:** Streaming em memória via Presigned URL com allowlist anti-SSRF (`ALLOWED_DOCUMENT_HOSTS`), teto de 10 MB e validação de header `%PDF-`.
- [x] **Tool Calling Resiliente (`httpx` + `tenacity`):** Connection pooling, timeouts granulares (`connect=2s`, `read=5s`), exponential backoff + jitter apenas em falhas transitórias (`429`/`5xx`/rede) e orçamento máximo de tempo (`stop_before_delay(8s)`).
- [x] **Fail Closed & Ponte Laravel -> FastAPI:** Degradação segura para `human_review` se o ERP ficar indisponível + `connectTimeout(3)->timeout(5)->retry(2, 500)` no job do Laravel.
- [x] **Rebrand do Projeto:** Atualização da identidade do sistema para **AuditGate**.

## Fase 5: Interface de Operação & Observabilidade (Vue 3 + Tailwind) — ✅ Concluída
- [x] Endpoints de leitura e ação humana no Laravel (`GET /api/invoices`, `GET /api/invoices/{id}`, `GET /api/invoices/{id}/file`, `POST /api/invoices/{id}/review`, `GET /api/dashboard/metrics`, `GET /api/purchase-orders`, `GET /api/vendors`).
- [x] **Design System Eye-Comfort:** Tema Claro Nude Quente (`#F4EFE8`) e Tema Escuro Grafite Fosco (`#1C1E21`) com persistência em `localStorage`, `JetBrains Mono` e `tabular-nums` (`docs/FRONTEND_DESIGN_SPEC.md`).
- [x] **Tela de Upload & Lista de Notas (`/`):** Modal drag-and-drop, filtros por status (`processing`, `auto_approved`, `needs_review`, `rejected`, `approved_by_human`), busca global, exportação CSV e polling automático.
- [x] **Fila Human-in-the-Loop (`/invoices/:id`):** Visão lado a lado estilo *GitHub PR Diff* (Pedido de Compra vs. Nota + `evidence_quote` literal), visualização de PDF e botões *Approve* / *Reject* com trava de imutabilidade.
- [x] **Dashboard FinOps de IA:** Protected Savings, custo total de LLM + distribuição de provedores, gráfico Dual-Axis *Latency vs. Cumulative Cost* e Donut *Audit Pipeline Breakdown*.

## Fase 6: Dockerização Completa Multi-Container (Hands-on DevOps) — ⏳ Pendente
- [ ] Criar `apps/erp-api/Dockerfile` multi-stage para PHP 8.3-FPM + extensões (`pdo_mysql`, `redis`, `pcntl`).
- [ ] Configurar container `nginx` dedicado servindo o Laravel + build estático do Vue 3.
- [ ] Separar os **3 pilares do Laravel** usando a mesma imagem no `docker-compose.yml`: `nginx`, `erp-api` (PHP-FPM) e `erp-queue` (`php artisan queue:work redis`).
- [ ] Conectar a rede interna entre containers (`mysql`, `redis`, `minio`, `erp-api`, `erp-queue`, `ai-engine`) via DNS do Compose usando Object Storage (`minio`) por Presigned URL.
- [ ] Validar subida limpa de ponta a ponta em 1 comando (`docker compose up -d --build`) + healthchecks.

## Fase 7: Polimento Final para o Mercado Internacional — ⏳ Pendente
- [ ] Revisar `README.md` final em inglês com instruções de 1 comando (`docker compose up`) e print/GIF do fluxo HITL.
- [ ] Checklist final de Definition of Done (DoD) antes de disparar candidaturas com `--foco gringa`.
