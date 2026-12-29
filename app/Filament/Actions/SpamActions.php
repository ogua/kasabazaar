<?php

namespace App\Filament\Actions;

use Filament\Resources\Components\Tab;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The suspected-spam tabs, column and actions shared by the lists of website submissions
 * (models using App\Models\Concerns\FlagsSpam).
 */
class SpamActions
{
    public const STAFF_REASON = 'Marked as spam by staff';

    /**
     * @param  class-string<Model>  $model
     * @return array<string, Tab>
     */
    public static function tabs(string $model, string $label): array
    {
        return [
            'genuine' => Tab::make($label)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->notSpam()),
            'spam' => Tab::make('Suspected spam')
                ->icon('heroicon-o-shield-exclamation')
                ->badge(fn (): ?int => $model::query()->suspectedSpam()->where('status', 'pending')->count() ?: null)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->suspectedSpam()),
        ];
    }

    public static function reasonColumn(): TextColumn
    {
        return TextColumn::make('spam_reason')
            ->label('Why it was held')
            ->wrap()
            ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) === 'spam');
    }

    public static function toggle(): Action
    {
        return Action::make('toggleSpam')
            ->label(fn (Model $record): string => $record->isSuspectedSpam() ? 'Not spam' : 'Mark as spam')
            ->icon(fn (Model $record): string => $record->isSuspectedSpam() ? 'heroicon-o-check-circle' : 'heroicon-o-shield-exclamation')
            ->color(fn (Model $record): string => $record->isSuspectedSpam() ? 'success' : 'gray')
            ->authorize('update')
            ->action(fn (Model $record): bool => $record->update([
                'spam_reason' => $record->isSuspectedSpam() ? null : self::STAFF_REASON,
            ]))
            ->successNotificationTitle('Moved');
    }

    /**
     * @return list<BulkAction>
     */
    public static function bulk(): array
    {
        $setReason = fn (?string $reason): \Closure => function (Collection $records) use ($reason): void {
            $records->filter(fn (Model $record): bool => Auth::user()->can('update', $record) && $record->isSuspectedSpam() === ($reason === null))
                ->each->update(['spam_reason' => $reason]);
        };

        return [
            BulkAction::make('markSpam')
                ->label('Mark as spam')
                ->icon('heroicon-o-shield-exclamation')
                ->action($setReason(self::STAFF_REASON))
                ->deselectRecordsAfterCompletion(),
            BulkAction::make('markNotSpam')
                ->label('Not spam')
                ->icon('heroicon-o-check-circle')
                ->action($setReason(null))
                ->deselectRecordsAfterCompletion(),
        ];
    }
}
