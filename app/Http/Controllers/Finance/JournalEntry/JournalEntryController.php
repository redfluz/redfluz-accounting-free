<?php

/**
 * ============================================================================
 *
 * @author      redfluz
 *
 * @github      https://github.com/redfluz
 *
 * @youtube     https://youtube.com/@redfluz
 *
 * @contact     corex2020@icloud.com
 *
 * @customer
 *
 * @copyright   Copyright (c) 2026 redfluz. All Rights Reserved.
 * ============================================================================
 *
 * PROPRIETARY AND CONFIDENTIAL
 *
 * All code, concepts, and intellectual property contained in this file are the
 * exclusive property of redfluz. Unauthorized copying, distribution, modification,
 * reverse engineering, or public display of this software via any medium is
 * strictly prohibited without explicit written permission from the copyright owner.
 */

namespace App\Http\Controllers\Finance\JournalEntry;

use App\Constants\FlashMessage;
use App\Enums\FileAction;
use App\Enums\FileResources;
use App\Enums\Finance\DocumentStatus;
use App\Enums\Finance\LedgerSubType;
use App\Enums\Finance\LedgerType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\JournalEntry\BatchApproveJournalEntryRequest;
use App\Http\Requests\Finance\JournalEntry\BatchCancelJournalEntryRequest;
use App\Http\Requests\Finance\JournalEntry\ReverseJournalEntryRequest;
use App\Http\Requests\Finance\JournalEntry\SearchJournalEntryChartsRequest;
use App\Http\Requests\Finance\JournalEntry\StoreJournalEntryRequest;
use App\Http\Requests\Finance\JournalEntry\UpdateJournalEntryRequest;
use App\Models\ChartOfAccount\Chart;
use App\Models\ChartOfAccount\ChartType;
use App\Models\Finance\Currency;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryChart;
use App\Models\System\Setting;
use App\Support\Data\Finance\JournalEntryData;
use App\Support\Posting\LedgerData;
use App\Support\Posting\Posting;
use App\Traits\GeneratesDocumentNumber;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function is_numeric;
use function is_string;

/**
 * Class JournalEntryController
 *
 * Handles journal entry record viewing, creation, editing, and approval.
 */
class JournalEntryController extends Controller
{
    use GeneratesDocumentNumber;

    /**
     * @param  Posting  $posting  The posting service for writing ledger rows.
     */
    public function __construct(private readonly Posting $posting) {}

    /**
     * Display a listing of the resource.
     * Display a paginated listing of journal entry records.
     *
     * @param  Request  $request  The incoming HTTP request instance containing query filters.
     * @return View The rendered journal entry index Blade view.
     */
    public function index(Request $request): View
    {
        $this->allows(FileResources::JOURNAL_ENTRIES);

        /** @var string|null $search */
        $search = $request->input('search');

        /** @var string|null $startDate */
        $startDate = $request->input('start_date');

        /** @var string|null $endDate */
        $endDate = $request->input('end_date');

        $entries = JournalEntry::query()
            ->with('charts')
            ->where('status', DocumentStatus::PENDING)
            ->when(is_string($search) && $search !== '', function ($q) use ($search) {
                $q->where(function ($sq) use ($search) {
                    $sq->where('document_number', 'like', "%$search%")
                        ->orWhere('reference_number', 'like', "%$search%")
                        ->orWhere('notes', 'like', "%$search%")
                        ->orWhereHas('charts', fn ($iq) => $iq
                            ->where('chart_code', 'like', "%$search%")
                            ->orWhere('chart_name', 'like', "%$search%")
                            ->orWhere('line_description', 'like', "%$search%")
                            ->orWhere('description', 'like', "%$search%"));
                });
            })
            ->when(is_string($startDate) && $startDate !== '', fn ($q) => $q->whereDate('date', '>=', $startDate))
            ->when(is_string($endDate) && $endDate !== '', fn ($q) => $q->whereDate('date', '<=', $endDate))
            ->latest('date')
            ->paginate(self::PER_PAGE_GRID_NORMAL)
            ->withQueryString();

        return view('finance.journal-entries.index', compact('entries', 'search', 'startDate', 'endDate'));
    }

    /**
     * Show the form for creating a new resource.
     * Show the form for creating a new journal entry.
     *
     * @return View The rendered journal entry creation form Blade view.
     */
    public function create(): View
    {
        $this->allows(FileResources::JOURNAL_ENTRIES, FileAction::ADD);

        /** @var Collection<int, Chart> $charts */
        $charts = Chart::query()
            ->whereNotNull('code')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        /** @var Collection<int, ChartType> $chartTypes */
        $chartTypes = ChartType::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        $prefillItems = [];
        $prefillDate = today()->format('Y-m-d');
        $prefillReference = null;
        $prefillNotes = null;

        return view(
            'finance.journal-entries.create',
            compact('charts', 'chartTypes', 'prefillItems', 'prefillDate', 'prefillReference', 'prefillNotes')
                + ['postingDateMin' => null, 'postingDateMax' => null]
        );
    }

    /**
     * Handle the incoming request to create a new resource.
     * Store a newly created journal entry with 10 fixed line items into the database table.
     *
     * @param  StoreJournalEntryRequest  $request  The validated journal entry being created.
     * @return RedirectResponse Redirect response to the journal entry index route.
     *
     * @throws Throwable
     */
    public function store(StoreJournalEntryRequest $request): RedirectResponse
    {
        $data = JournalEntryData::from($request->validated());
        [$lines, $totalDebit, $totalCredit] = $this->prepareJournalLines($request->validated());

        DB::transaction(function () use ($data, $lines, $totalDebit, $totalCredit): void {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->create([
                'document_number' => $this->generateDocumentNumber(LedgerSubType::JOURNAL),
                'reference_number' => $data->referenceNumber,
                'date' => $data->date,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'status' => DocumentStatus::PENDING,
                'notes' => $data->notes,
            ]);

            $now = now();
            $itemRows = collect($lines)
                ->map(fn (array $line, int $index): array => $line + [
                    'id' => (string) Str::uuid7(),
                    'journal_entry_id' => $entry->id,
                    'document_number' => $entry->document_number,
                    'reference_number' => $entry->reference_number ?: $entry->document_number,
                    'date' => $entry->date,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();
            JournalEntryChart::query()->insert($itemRows);
        });

        return redirect()
            ->route('finance.journal-entries.index')
            ->with('success', FlashMessage::created(FileResources::JOURNAL_ENTRIES));
    }

    /**
     * Display the specified resource.
     * Display one journal entry and its line items.
     *
     * @param  JournalEntry  $journalEntry  The journal entry resource instance.
     * @return View Returns the rendered Blade view.
     */
    public function show(JournalEntry $journalEntry): View
    {
        $this->allows(FileResources::JOURNAL_ENTRIES);
        $journalEntry->load('charts');

        $reversalNumber = JournalEntry::query()
            ->where('document_original', $journalEntry->document_number)
            ->value('document_number');

        return view(
            'finance.journal-entries.show',
            compact('journalEntry', 'reversalNumber') + ['postingDateMin' => null, 'postingDateMax' => null]
        );
    }

    /**
     * Stream one journal entry as a PDF document.
     *
     * @param  JournalEntry  $journalEntry  The journal entry resource instance.
     * @return Response Returns the HTTP response.
     */
    public function pdf(JournalEntry $journalEntry): Response
    {
        $this->allows(FileResources::JOURNAL_ENTRIES);
        $journalEntry->load('charts');
        $setting = Setting::query()->first();

        return Pdf::loadView(
            'finance.journal-entries.pdf',
            compact('journalEntry', 'setting')
        )
            ->setPaper('a4')
            ->stream($journalEntry->document_number.'.pdf');
    }

    /**
     * Show the form for editing an open resource.
     * Show the form for editing an existing journal entry.
     *
     * @param  JournalEntry  $journalEntry  The journal entry instance to edit.
     * @return View The rendered edit view.
     */
    public function edit(JournalEntry $journalEntry): View
    {
        $this->allows(FileResources::JOURNAL_ENTRIES, FileAction::UPDATE);
        $this->abortIfApproved($journalEntry);

        $journalEntry->load('charts');

        /** @var Collection<int, Chart> $charts */
        $charts = Chart::query()
            ->whereNotNull('code')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        /** @var Collection<int, ChartType> $chartTypes */
        $chartTypes = ChartType::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('finance.journal-entries.edit', compact('journalEntry', 'charts', 'chartTypes'));
    }

    /**
     * Update an existing resource by its object.
     * Update an existing journal entry record and its line items.
     *
     * @param  UpdateJournalEntryRequest  $request  The validated journal entry being saved.
     * @param  JournalEntry  $journalEntry  The journal entry instance to update.
     * @return RedirectResponse Redirect response back to the index view.
     *
     * @throws Throwable
     */
    public function update(UpdateJournalEntryRequest $request, JournalEntry $journalEntry): RedirectResponse
    {
        $data = JournalEntryData::from($request->validated());
        [$lines, $totalDebit, $totalCredit] = $this->prepareJournalLines($request->validated());

        DB::transaction(function () use ($journalEntry, $data, $lines, $totalDebit, $totalCredit): void {
            $lockedEntry = JournalEntry::query()
                ->whereKey($journalEntry->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->abortIfApproved($lockedEntry);

            $lockedEntry->update([
                'reference_number' => $data->referenceNumber,
                'date' => $data->date,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'notes' => $data->notes,
            ]);

            JournalEntryChart::query()
                ->where('journal_entry_id', $lockedEntry->id)
                ->delete();

            $now = now();
            $itemRows = collect($lines)
                ->map(fn (array $line, int $index): array => $line + [
                    'id' => (string) Str::uuid7(),
                    'journal_entry_id' => $lockedEntry->id,
                    'document_number' => $lockedEntry->document_number,
                    'reference_number' => $lockedEntry->reference_number ?: $lockedEntry->document_number,
                    'date' => $lockedEntry->date,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();
            JournalEntryChart::query()->insert($itemRows);
        });

        return redirect()
            ->route('finance.journal-entries.index')
            ->with('success', FlashMessage::updated(FileResources::JOURNAL_ENTRIES));
    }

    /**
     * Approve a pending journal entry and post its lines to the General Ledger.
     *
     * Each line is validated again during approval because pending journal data may
     * originate from an older application version, an import, or a direct database
     * correction. The posting transaction enforces these accounting rules:
     *
     * 1. Every line must carry an account because a line without one has no
     *    ledger destination.
     * 2. Debit and credit cannot both be zero because a zero-value line has no
     *    financial effect and must not become part of the General Ledger history.
     * 3. Debit and credit cannot both contain positive amounts because one
     *    line represents only one side of the double-entry transaction.
     *
     * Approval is atomic: either every valid line is posted and the entry becomes
     * posted, or the complete transaction is rolled back without changing the ledger.
     *
     * @param  JournalEntry  $journalEntry  The journal entry to approve.
     * @return RedirectResponse Redirect response to the index route.
     *
     * @throws Throwable
     * @throws Throwable
     */
    public function approve(JournalEntry $journalEntry): RedirectResponse
    {
        $this->allows(FileResources::JOURNAL_ENTRIES, FileAction::APPROVE);

        DB::transaction(function () use ($journalEntry): void {
            $lockedEntry = JournalEntry::query()
                ->with('charts')
                ->whereKey($journalEntry->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->abortIfApproved($lockedEntry);

            $itemIds = $lockedEntry->charts->modelKeys();
            abort_if($itemIds === [], 422, __('journal_entries.lines_required'));

            foreach ($lockedEntry->charts as $index => $item) {
                $hasAccount = $item->chart_id !== null;
                $hasDebitAmount = bccomp((string) $item->debit_amount, '0.00', 2) === 1;
                $hasCreditAmount = bccomp((string) $item->credit_amount, '0.00', 2) === 1;

                if (! $hasAccount) {
                    throw ValidationException::withMessages([
                        'items.'.$index.'.chart_id' => __('journal_entries.account_required'),
                    ]);
                }

                if (! $hasDebitAmount && ! $hasCreditAmount) {
                    throw ValidationException::withMessages([
                        'items.'.$index.'.debit_amount' => __('journal_entries.amount_required'),
                    ]);
                }

                if ($hasDebitAmount && $hasCreditAmount) {
                    throw ValidationException::withMessages([
                        'items.'.$index.'.debit_amount' => __('journal_entries.one_side_only'),
                    ]);
                }
            }

            /** @var string|null $currencyId */
            $currencyId = Currency::query()->where('is_default', true)->value('id');

            /** @var list<LedgerData> $ledgerDtos */
            $ledgerDtos = $lockedEntry->charts
                ->map(fn (JournalEntryChart $item): LedgerData => new LedgerData(
                    id: $item->id,
                    chartId: $item->chart_id,
                    companyId: $item->company_id,
                    currencyId: $item->currency_id ?? $currencyId,
                    type: $item->type,
                    subtype: $item->subtype,
                    documentNumber: $item->document_number,
                    referenceNumber: $item->reference_number,
                    date: $item->date,
                    chartCode: $item->chart_code,
                    chartName: $item->chart_name,
                    companyName: $item->company_name,
                    description: $lockedEntry->notes,
                    lineDescription: $item->line_description,
                    debitAmount: (string) $item->debit_amount,
                    creditAmount: (string) $item->credit_amount,
                    createdAt: now(),
                    updatedAt: now(),
                ))
                ->values()
                ->all();

            $this->posting->generalLedger($ledgerDtos);

            $lockedEntry->update(['status' => DocumentStatus::POSTED]);
            $this->attributeApproved($lockedEntry);
        });

        return redirect()
            ->route('finance.journal-entries.history.index')
            ->with('success', __('journal_entries.approved_success'));
    }

    /**
     * Reverse a posted journal entry without deleting or modifying its history.
     *
     * Reversal is available only for an original posted entry. A pending entry must
     * be edited instead, a reversal entry cannot itself be undone through this action,
     * and an original entry can be reversed only once. The posted General Ledger rows
     * are used as the authoritative source. A new posted journal is created with every
     * debit and credit swapped, while the original journal and ledger rows remain intact.
     * The reversal date is fixed to the current application date and must belong to an
     * open posting period. A reason is mandatory to explain why the correction was made.
     *
     * @param  ReverseJournalEntryRequest  $request  Request containing the reversal reason.
     * @param  JournalEntry  $journalEntry  Original posted journal entry to reverse.
     * @return RedirectResponse Redirect response to the original journal entry.
     *
     * @throws ValidationException
     * @throws Throwable
     */
    public function reverse(ReverseJournalEntryRequest $request, JournalEntry $journalEntry): RedirectResponse
    {
        /** @var array{reason: string} $validated */
        $validated = $request->validated();
        $reversalDate = now()->toDateString();

        DB::transaction(function () use ($journalEntry, $validated, $reversalDate): void {
            $lockedEntry = JournalEntry::query()
                ->with('charts')
                ->whereKey($journalEntry->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $lockedEntry->status !== DocumentStatus::POSTED,
                409,
                __('journal_entries.reversal_posted_only')
            );
            abort_if(
                $lockedEntry->document_original !== null,
                409,
                __('journal_entries.reversal_cannot_reverse')
            );
            abort_if(
                $lockedEntry->undone_at !== null,
                409,
                __('journal_entries.reversal_already_exists')
            );

            $itemIds = $lockedEntry->charts->modelKeys();
            abort_if($itemIds === [], 422, __('journal_entries.lines_required'));

            $sumCredit = $lockedEntry->charts->sum('credit_amount');
            $totalDebit = number_format(
                is_numeric($sumCredit) ? (float) $sumCredit : 0.0,
                2,
                '.',
                ''
            );
            $sumDebit = $lockedEntry->charts->sum('debit_amount');
            $totalCredit = number_format(
                is_numeric($sumDebit) ? (float) $sumDebit : 0.0,
                2,
                '.',
                ''
            );

            abort_if(
                bccomp($totalDebit, '0.00', 2) !== 1 || bccomp($totalDebit, $totalCredit, 2) !== 0,
                422,
                __('journal_entries.unbalanced_entry_error')
            );

            $reversalEntry = JournalEntry::query()->create([
                'document_number' => $this->generateDocumentNumber(LedgerSubType::JOURNAL),
                'reference_number' => $lockedEntry->document_number,
                'document_original' => $lockedEntry->document_number,
                'date' => $reversalDate,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'status' => DocumentStatus::POSTED,
                'notes' => $validated['reason'],
            ]);

            $this->attributeUndone($lockedEntry);

            $now = now();

            /** @var list<LedgerData> $ledgerDtos */
            $ledgerDtos = $lockedEntry->charts
                ->map(function (JournalEntryChart $item) use ($reversalEntry, $validated, $now): LedgerData {
                    return new LedgerData(
                        id: (string) Str::uuid7(),
                        chartId: $item->chart_id,
                        companyId: $item->company_id,
                        currencyId: $item->currency_id,
                        type: LedgerType::JOURNAL,
                        subtype: LedgerSubType::JOURNAL,
                        documentNumber: $reversalEntry->document_number,
                        referenceNumber: $reversalEntry->reference_number ?: $reversalEntry->document_number,
                        date: $reversalEntry->date,
                        chartCode: $item->chart_code,
                        chartName: $item->chart_name,
                        companyName: $item->company_name,
                        description: $validated['reason'],
                        lineDescription: __('journal_entries.reversal_line_description', [
                            'document_number' => $item->document_number,
                            'description' => $item->line_description ?? $item->description ?? '-',
                        ]),
                        debitAmount: (string) $item->credit_amount,
                        creditAmount: (string) $item->debit_amount,
                        createdAt: $now,
                        updatedAt: $now,
                    );
                })
                ->values()
                ->all();

            $chartRows = array_map(
                fn (LedgerData $dto): array => [
                    'id' => $dto->id,
                    'journal_entry_id' => $reversalEntry->id,
                    'chart_id' => $dto->chartId,
                    'company_id' => $dto->companyId,
                    'currency_id' => $dto->currencyId,
                    'type' => LedgerType::JOURNAL->value,
                    'subtype' => LedgerSubType::JOURNAL->value,
                    'document_number' => $dto->documentNumber,
                    'reference_number' => $dto->referenceNumber,
                    'date' => $dto->date,
                    'chart_code' => $dto->chartCode,
                    'chart_name' => $dto->chartName,
                    'company_name' => $dto->companyName,
                    'description' => null,
                    'line_description' => $dto->lineDescription,
                    'debit_amount' => $dto->debitAmount,
                    'credit_amount' => $dto->creditAmount,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ],
                $ledgerDtos,
            );

            JournalEntryChart::query()->insert($chartRows);

            $this->posting->generalLedger($ledgerDtos);
        });

        return redirect()
            ->route('finance.journal-entries.show', $journalEntry)
            ->with('success', __('journal_entries.reversal_success'));
    }

    /**
     * Remove a resource by its object.
     *
     * @param  JournalEntry  $journalEntry  The journal entry instance to remove.
     * @return RedirectResponse Redirect response to the index route.
     *
     * @throws Throwable
     */
    public function destroy(JournalEntry $journalEntry): RedirectResponse
    {
        $this->allows(FileResources::JOURNAL_ENTRIES, FileAction::REMOVE);

        DB::transaction(function () use ($journalEntry): void {
            $lockedEntry = JournalEntry::query()
                ->whereKey($journalEntry->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->abortIfApproved($lockedEntry);
            JournalEntryChart::query()
                ->where('journal_entry_id', $lockedEntry->id)
                ->delete();
            JournalEntry::query()->whereKey($lockedEntry->id)->delete();
        });

        return redirect()
            ->route('finance.journal-entries.index')
            ->with('success', FlashMessage::deleted(FileResources::JOURNAL_ENTRIES));
    }

    /**
     * Convert validated rows into single-sided journal line rows.
     *
     * Every resolved line carries one account, its code and name snapshot, the
     * settings currency, and exactly one non-zero amount side, so the row can be
     * stored as-is and later copied into the General Ledger without reshaping.
     *
     * @param  array<string, mixed>  $validated  The validated journal-entry data.
     * @return array{0: array<int, array<string, mixed>>, 1: string, 2: string}
     *
     * @throws ValidationException When an account is missing, both sides are
     *                             filled, or the entry does not balance.
     */
    private function prepareJournalLines(array $validated): array
    {
        /** @var Collection<string, Chart> $charts */
        $charts = Chart::query()
            ->whereNotNull('code')
            ->get(['id', 'code', 'name'])
            ->keyBy(fn (Chart $chart): string => (string) $chart->id);

        /** @var string|null $settingsCurrencyId */
        $settingsCurrencyId = Setting::query()->value('currency_id');

        /** @var string|null $defaultCurrencyId */
        $defaultCurrencyId = Currency::query()->where('is_default', true)->value('id');

        /** @var string|null $currencyId */
        $currencyId = $settingsCurrencyId ?? $defaultCurrencyId;

        $lines = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';

        /** @var array<int, array<string, mixed>> $items */
        $items = $validated['items'];
        foreach ($items as $index => $item) {
            /** @var string $chartId */
            $chartId = $item['chart_id'] ?? '';
            $debitRaw = $item['debit_amount'] ?? 0;
            $creditRaw = $item['credit_amount'] ?? 0;
            $debit = number_format(is_numeric($debitRaw) ? (float) $debitRaw : 0.0, 2, '.', '');
            $credit = number_format(is_numeric($creditRaw) ? (float) $creditRaw : 0.0, 2, '.', '');
            $hasDebit = bccomp($debit, '0.00', 2) === 1;
            $hasCredit = bccomp($credit, '0.00', 2) === 1;

            if ($chartId === '' && ! $hasDebit && ! $hasCredit) {
                continue;
            }

            $chart = $charts->get($chartId);

            if (! $chart) {
                throw ValidationException::withMessages([
                    'items.'.$index.'.chart_id' => __('journal_entries.account_required'),
                ]);
            }

            if ($hasDebit === $hasCredit) {
                throw ValidationException::withMessages([
                    'items.'.$index.'.debit_amount' => __('journal_entries.one_side_only'),
                ]);
            }

            $lines[] = [
                'chart_id' => $chart->id,
                'company_id' => null,
                'currency_id' => $currencyId,
                'type' => LedgerType::JOURNAL->value,
                'subtype' => LedgerSubType::JOURNAL->value,
                'chart_code' => $chart->code,
                'chart_name' => $chart->name,
                'company_name' => null,
                'description' => null,
                'line_description' => $item['description'] ?? null,
                'debit_amount' => $debit,
                'credit_amount' => $credit,
            ];
            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalCredit = bcadd($totalCredit, $credit, 2);
        }

        if ($lines === [] || bccomp($totalDebit, '0.00', 2) !== 1) {
            throw ValidationException::withMessages([
                'items' => __('journal_entries.lines_required'),
            ]);
        }

        if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
            throw ValidationException::withMessages([
                'total_debit' => __('journal_entries.unbalanced_entry_error'),
            ]);
        }

        return [$lines, $totalDebit, $totalCredit];
    }

    /**
     * Give every posted ledger row a stable line reference.
     *
     * @param  JournalEntry  $entry  The entry resource instance.
     * @param  int  $position  The position value.
     * @return string Returns the resulting string value.
     */
    /**
     * Approve multiple journal entries and post them to the general ledger.
     *
     * @param  BatchApproveJournalEntryRequest  $request  The HTTP request instance containing entry IDs to approve.
     *
     * @throws Throwable
     */
    public function batchApprove(BatchApproveJournalEntryRequest $request): RedirectResponse
    {
        $count = 0;

        DB::transaction(function () use ($request, &$count): void {
            /** @var array<string> $entryIds */
            $entryIds = $request->input('entry_ids');
            foreach ($entryIds as $entryId) {
                $lockedEntry = JournalEntry::query()
                    ->with('charts')
                    ->whereKey($entryId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedEntry->status === DocumentStatus::POSTED) {
                    throw ValidationException::withMessages([
                        'entry_ids' => __('common.batch_rejected.already_posted', ['number' => $entryId]),
                    ]);
                }

                $itemIds = $lockedEntry->charts->modelKeys();
                if ($itemIds === []) {
                    throw ValidationException::withMessages([
                        'entry_ids' => __('common.batch_rejected.no_lines', ['number' => $entryId]),
                    ]);
                }

                /** @var string|null $currencyId */
                $currencyId = Currency::query()->where('is_default', true)->value('id');

                /** @var list<LedgerData> $ledgerDtos */
                $ledgerDtos = $lockedEntry->charts
                    ->map(fn (JournalEntryChart $item): LedgerData => new LedgerData(
                        id: $item->id,
                        chartId: $item->chart_id,
                        companyId: $item->company_id,
                        currencyId: $item->currency_id ?? $currencyId,
                        type: $item->type,
                        subtype: $item->subtype,
                        documentNumber: $item->document_number,
                        referenceNumber: $item->reference_number,
                        date: $item->date,
                        chartCode: $item->chart_code,
                        chartName: $item->chart_name,
                        companyName: $item->company_name,
                        description: $lockedEntry->notes,
                        lineDescription: $item->line_description,
                        debitAmount: (string) $item->debit_amount,
                        creditAmount: (string) $item->credit_amount,
                        createdAt: now(),
                        updatedAt: now(),
                    ))
                    ->values()
                    ->all();

                $this->posting->generalLedger($ledgerDtos);
                $lockedEntry->update(['status' => DocumentStatus::POSTED]);
                $this->attributeApproved($lockedEntry);

                $count++;
            }
        });

        return redirect()
            ->route('finance.journal-entries.history.index')
            ->with('success', __('common.messages.batch_approved', ['count' => $count]));
    }

    /**
     * Cancel multiple pending journal entries.
     *
     * @param  BatchCancelJournalEntryRequest  $request  The HTTP request instance containing entry IDs.
     * @return RedirectResponse Redirects to the specified route.
     */
    public function batchCancel(BatchCancelJournalEntryRequest $request): RedirectResponse
    {
        /** @var array<string> $entryIds */
        $entryIds = $request->input('entry_ids');

        $count = 0;

        /** @var JournalEntry $entry */
        foreach (JournalEntry::query()->whereIn('id', $entryIds)->where('status', DocumentStatus::PENDING)->get() as $entry) {
            $entry->update(['status' => DocumentStatus::CANCELLED]);
            $this->attributeCancelled($entry);
            $count++;
        }

        return redirect()
            ->route('finance.journal-entries.cancelled.index')
            ->with('success', __('common.messages.batch_cancelled', ['count' => $count]));
    }

    /**
     * Search the chart of accounts for the journal entry account picker.
     *
     * The picker searches instead of listing every account in a dropdown, so this
     * answers the typed text, matched against code, name or account type, and the
     * optional type filter, with the accounts that fit. The list is ordered by
     * code and capped, which is as much as the dialog's table can show at once.
     *
     * @param  SearchJournalEntryChartsRequest  $request  The search carrying the typed text and the optional account type filter.
     * @return JsonResponse The matching accounts as id, code, name and type for the picker table.
     */
    public function searchCharts(SearchJournalEntryChartsRequest $request): JsonResponse
    {
        /** @var array{q?: string|null, type_id?: string|null} $validated */
        $validated = $request->validated();

        $search = trim((string) ($validated['q'] ?? ''));
        $typeId = (string) ($validated['type_id'] ?? '');

        /** @var Collection<int, Chart> $charts */
        $charts = Chart::query()
            ->with('chartType')
            ->whereNotNull('code')
            ->when($search !== '', function ($chartQuery) use ($search): void {
                $chartQuery->where(function ($innerQuery) use ($search): void {
                    $innerQuery->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhereHas('chartType', fn ($typeQuery) => $typeQuery->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($typeId !== '', fn ($chartQuery) => $chartQuery->where('chart_type_id', $typeId))
            ->orderBy('code')
            ->limit(50)
            ->get()
            ->map(fn (Chart $chart): array => [
                'id' => $chart->id,
                'code' => $chart->code,
                'name' => $chart->name,
                'type' => $chart->chartType->name ?? '',
            ]);

        return response()->json($charts);
    }

    /**
     * Prevent approved entries from being edited, removed, or approved twice.
     *
     * @param  JournalEntry  $journalEntry  The journal entry resource instance.
     * @return void Returns nothing.
     */
    private function abortIfApproved(JournalEntry $journalEntry): void
    {
        abort_if(
            $journalEntry->status === DocumentStatus::POSTED,
            409,
            __('journal_entries.approved_locked')
        );
    }
}
