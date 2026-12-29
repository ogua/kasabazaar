<?php

namespace App\Filament\Pages;

use App\Services\Audit\Audit;
use App\Services\Billing\BillingSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Import tax rates and late-fee rules. Changing a rate affects shipments created afterwards:
 * each shipment keeps the rates it was first taxed at.
 */
class BillingSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Tax & Late Fees';

    protected static ?string $title = 'Tax & Late Fees';

    protected static ?string $slug = 'tax-and-late-fees';

    protected static ?int $navigationSort = 98;

    protected static string $view = 'filament.pages.sms-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill($this->currentSettings());
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Start date')
                    ->description('Tax, due dates, late fees and automatic reminders only ever apply to shipments created on or after this date.')
                    ->schema([
                        DatePicker::make('effective_from')
                            ->label('Applies from')
                            ->native(false)
                            ->required(),
                    ]),

                Section::make('Import duty & taxes')
                    ->description('Confirm these with your clearing agent. A shipment keeps the rates it was first taxed at, so a change here never alters an invoice already issued.')
                    ->schema([
                        Toggle::make('tax_enabled')
                            ->label('Add import tax to new shipments')
                            ->columnSpanFull(),
                        ...collect(BillingSettings::TAX_RATE_LABELS)
                            ->map(fn (string $label, string $key): TextInput => TextInput::make("tax_rate_{$key}")
                                ->label($label)
                                ->suffix('%')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(100)
                                ->required()
                                ->helperText($key === 'personal' ? 'Of the declared value of household goods. The rates below are for commercial goods and vehicles.' : null))
                            ->values()
                            ->all(),
                    ])
                    ->columns(3),

                Section::make('Late payment')
                    ->description('A one-time fee on whatever is still unpaid when the payment period ends. The invoice wording quotes these figures.')
                    ->schema([
                        Toggle::make('late_fee_enabled')
                            ->label('Charge a late fee')
                            ->columnSpanFull(),
                        TextInput::make('late_fee_percent')->label('Late fee')->suffix('%')->numeric()->minValue(0)->maxValue(100)->required(),
                        TextInput::make('late_fee_days')->label('Days to pay in full')->numeric()->integer()->minValue(1)->maxValue(365)->required(),
                    ])
                    ->columns(3),
            ])
            ->statePath('data');
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')->label('Save settings')->submit('save'),
        ];
    }

    public function save(): void
    {
        $before = $this->currentSettings();
        $data = $this->form->getState();

        foreach ($data as $key => $value) {
            BillingSettings::set($key, $value);
        }

        $changed = array_keys(array_filter($data, fn (mixed $value, string $key): bool => (string) $value !== (string) ($before[$key] ?? ''), ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            Audit::event(null, 'billing_settings_changed', 'Tax and late-fee settings changed: '.implode(', ', $changed), [
                'old' => array_intersect_key($before, array_flip($changed)),
                'attributes' => array_intersect_key($data, array_flip($changed)),
            ], true);
        }

        Notification::make()->title('Settings saved.')->success()->send();
    }

    /**
     * @return array<string, mixed>
     */
    private function currentSettings(): array
    {
        return [
            'effective_from' => BillingSettings::effectiveFrom()->toDateString(),
            'tax_enabled' => BillingSettings::taxEnabled(),
            ...collect(BillingSettings::taxRates())->mapWithKeys(fn (float $rate, string $key): array => ["tax_rate_{$key}" => $rate])->all(),
            'late_fee_enabled' => BillingSettings::lateFeeEnabled(),
            'late_fee_percent' => BillingSettings::lateFeePercent(),
            'late_fee_days' => BillingSettings::lateFeeDays(),
        ];
    }
}
