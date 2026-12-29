<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ShipmentResource;
use App\Models\Payment;
use App\Models\Shipment;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\LateFeeService;
use App\Services\Billing\PaymentReminderService;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everyone who owes money on a shipment in this branch, oldest debt first. Debts from before
 * the late-fee start date are here too: they are never charged a fee or reminded
 * automatically, so this is where staff chase them.
 */
class PaymentDefaulters extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $title = 'Payment Defaulters';

    protected static string $view = 'filament.pages.payment-defaulters';

    /** Ages in days past due, as used by the filter. */
    private const AGES = ['1' => '1–30 days', '31' => '31–60 days', '61' => '61–90 days', '91' => 'Over 90 days'];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('view_any_payment') ?? false;
    }

    /**
     * @return Builder<Shipment>
     */
    private function overdue(): Builder
    {
        return PaymentReminderService::owing()
            ->where('branch_id', Filament::getTenant()?->id)
            ->whereRaw(self::dueDateSql().' < ?', [now()->toDateString()]);
    }

    /**
     * The due date, or the end of the same payment period for a shipment that never had one.
     */
    private static function dueDateSql(): string
    {
        return 'DATE(COALESCE(payment_due_at, DATE_ADD(created_at, INTERVAL '.BillingSettings::lateFeeDays().' DAY)))';
    }

    /**
     * @return array{count: int, owed: float, fees: float, over_90: float}
     */
    public function summary(): array
    {
        $row = $this->overdue()->toBase()
            ->selectRaw('COUNT(*) as shipments, COALESCE(SUM(total - paid), 0) as owed, COALESCE(SUM(late_fee), 0) as fees')
            ->selectRaw('COALESCE(SUM(CASE WHEN DATEDIFF(?, '.self::dueDateSql().') > 90 THEN total - paid ELSE 0 END), 0) as over_90', [now()->toDateString()])
            ->first();

        return ['count' => (int) $row->shipments, 'owed' => (float) $row->owed, 'fees' => (float) $row->fees, 'over_90' => (float) $row->over_90];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->overdue()->with(['client'])->withMax('paymentReminders', 'sent_at'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw(self::dueDateSql()))
            ->columns([
                Tables\Columns\TextColumn::make('shipping_reference')
                    ->label('Shipment')
                    ->searchable()
                    ->url(fn (Shipment $record): string => ShipmentResource::getUrl('edit', ['record' => $record]))
                    ->description(fn (Shipment $record): ?string => BillingSettings::covers($record) ? null : 'Before '.BillingSettings::effectiveFrom()->format('M Y').': no fee, not reminded automatically'),

                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable()
                    ->description(fn (Shipment $record): ?string => $record->client?->phone),

                Tables\Columns\TextColumn::make('days_overdue')
                    ->label('Overdue')
                    ->state(fn (Shipment $record): int => $record->daysOverdue())
                    ->suffix(' days')
                    ->badge()
                    ->color(fn (int $state): string => $state > 60 ? 'danger' : ($state > 30 ? 'warning' : 'gray')),

                Tables\Columns\TextColumn::make('total')->money('USD')->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('paid')->money('USD')->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('balance')
                    ->state(fn (Shipment $record): float => $record->balanceFromPaid())
                    ->money('USD')
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('total - paid '.($direction === 'desc' ? 'desc' : 'asc'))),

                Tables\Columns\TextColumn::make('late_fee')
                    ->label('Late fee')
                    ->money('USD')
                    ->alignEnd()
                    ->description(fn (Shipment $record): ?string => $record->late_fee_waived_at ? 'Waived' : null),

                Tables\Columns\TextColumn::make('payment_reminders_max_sent_at')
                    ->label('Last reminder')
                    ->since()
                    ->placeholder('Never'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('age')
                    ->label('Overdue by')
                    ->options(self::AGES)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query : $query->whereRaw(
                        'DATEDIFF(?, '.self::dueDateSql().') BETWEEN ? AND ?',
                        [now()->toDateString(), (int) $data['value'], (int) $data['value'] === 91 ? 100000 : (int) $data['value'] + 29]
                    )),

                Tables\Filters\TernaryFilter::make('period')
                    ->label('Late-fee rules')
                    ->placeholder('All debts')
                    ->trueLabel('Covered')
                    ->falseLabel('Older debts')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('created_at', '>=', BillingSettings::effectiveFrom()),
                        false: fn (Builder $query): Builder => $query->where('created_at', '<', BillingSettings::effectiveFrom()),
                    ),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    $this->remindAction(),
                    $this->recordPaymentAction(),
                    $this->waiveAction(),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('remind_selected')
                    ->label('Send reminder')
                    ->icon('heroicon-o-bell-alert')
                    ->requiresConfirmation()
                    ->modalDescription('Each sender gets an email and a text message with their balance and a link to pay. Anyone already reminded today is skipped.')
                    ->visible(fn (): bool => auth()->user()?->can('create_payment') ?? false)
                    ->action(function (Collection $records, PaymentReminderService $reminders): void {
                        $sent = $records->filter(fn (Shipment $shipment): bool => $reminders->sendManually($shipment, auth()->user()))->count();

                        Notification::make()
                            ->title("Sent {$sent} reminder(s).")
                            ->body($sent < $records->count() ? ($records->count() - $sent).' skipped: already reminded today.' : null)
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateIcon('heroicon-o-check-circle')
            ->emptyStateHeading('Nobody is overdue')
            ->emptyStateDescription('Shipments appear here once their payment date has passed with money still owing.');
    }

    private function remindAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('remind')
            ->label('Send reminder')
            ->icon('heroicon-o-bell-alert')
            ->requiresConfirmation()
            ->modalDescription(fn (Shipment $record): string => 'Emails and texts '.($record->client?->name ?? 'the sender').' their balance of $'.number_format($record->balanceFromPaid(), 2).' with a link to pay.')
            ->visible(fn (): bool => auth()->user()?->can('create_payment') ?? false)
            ->action(function (Shipment $record, PaymentReminderService $reminders): void {
                $sent = $reminders->sendManually($record, auth()->user());

                Notification::make()
                    ->title($sent ? 'Reminder sent.' : 'Already reminded today.')
                    ->status($sent ? 'success' : 'warning')
                    ->send();
            });
    }

    private function recordPaymentAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('record_payment')
            ->label('Record payment')
            ->icon('heroicon-o-banknotes')
            ->visible(fn (): bool => auth()->user()?->can('create_payment') ?? false)
            ->form([
                DateTimePicker::make('paid_on')
                    ->label('Date paid')
                    ->default(now())
                    ->maxDate(now()->addDay())
                    ->helperText('Use the day the money was paid. If that was on or before the due date, any late fee is taken off.')
                    ->required(),
                Select::make('paying_method')
                    ->options([
                        'CASH' => 'Cash', 'Zelle' => 'Zelle', 'Cash App' => 'Cash App', 'BANK TRANSFER' => 'Bank Transfer',
                        'CREDIT/DEBIT CARD' => 'Card', 'CHEQUE' => 'Cheque', 'PAYPAL' => 'PayPal',
                    ])
                    ->native(false)
                    ->required(),
                TextInput::make('amount')
                    ->label('Amount (USD)')
                    ->prefix('$')
                    ->numeric()
                    ->minValue(0.01)
                    ->default(fn (Shipment $record): float => $record->balanceFromPaid())
                    ->required(),
                Textarea::make('payment_note')->label('Note')->rows(2),
            ])
            ->action(function (Shipment $record, array $data): void {
                Payment::create([
                    ...$data,
                    'branch_id' => $record->branch_id,
                    'user_id' => auth()->id(),
                    'shipment_id' => $record->id,
                    'currency' => 'USD',
                    'payment_type' => 'credit',
                    'payment_ref' => 'PAY-'.strtoupper(bin2hex(random_bytes(4))),
                    'change' => 0,
                ]);

                Notification::make()
                    ->title('Payment recorded.')
                    ->body('Balance now $'.number_format($record->refresh()->outstanding_balance, 2).'.')
                    ->success()
                    ->send();
            });
    }

    private function waiveAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('waive')
            ->label('Waive late fee')
            ->icon('heroicon-o-hand-raised')
            ->color('danger')
            ->visible(fn (Shipment $record): bool => BillingSettings::covers($record)
                && $record->late_fee_waived_at === null
                && (auth()->user()?->can('update_payment') ?? false))
            ->modalDescription('Takes the fee off the balance, or stops one being charged. It cannot be put back.')
            ->form([
                Textarea::make('reason')->required()->maxLength(500)->rows(2),
            ])
            ->action(function (Shipment $record, array $data, LateFeeService $lateFees): void {
                $lateFees->waive($record, $data['reason'], auth()->user());

                Notification::make()->title('Late fee waived.')->success()->send();
            });
    }
}
