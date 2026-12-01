<?php

namespace App\Filament\Pages;

use App\Models\AccountLoginState;
use App\Models\ManualAccountBlock;
use App\Models\User;
use App\Support\Security\AuthSecurity;
use App\Support\Security\SecurityAdmin;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Accounts with failed sign-ins, automatic lockouts and manual blocks. Every action re-checks its permission in SecurityAdmin. */
class AccountSecurity extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.security.accounts';

    protected static ?string $slug = 'security-accounts';

    protected static ?string $title = 'Account security';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 6;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('security.view') ?? false;
    }

    /** @return list<array{label: string, value: int, color: string}> */
    public function cards(): array
    {
        $attention = min(AuthSecurity::thresholds('admin_notify_at') ?: [5]);

        return [
            ['label' => 'Accounts with failed sign-ins', 'value' => AccountLoginState::query()->where('failed_attempts', '>', 0)->count(), 'color' => 'gray'],
            ['label' => 'Currently locked', 'value' => AccountLoginState::query()->where('locked_until', '>', now())->count(), 'color' => 'warning'],
            ['label' => 'Manually blocked', 'value' => ManualAccountBlock::query()->active()->distinct('user_id')->count('user_id'), 'color' => 'danger'],
            ['label' => 'Need attention', 'value' => AccountLoginState::query()->where('failed_attempts', '>=', $attention)->count(), 'color' => 'danger'],
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => User::query()
                ->select('users.*')
                ->leftJoin('account_login_states as s', 's.user_id', '=', 'users.id')
                ->addSelect('s.failed_attempts', 's.first_failed_at', 's.last_failed_at', 's.locked_until', 's.recent_ips as recent_ips_json')
                ->withExists(['manualBlocks as is_blocked' => fn ($q) => $q->active()])
                ->withMax(['manualBlocks as block_expires_at' => fn ($q) => $q->active()], 'expires_at')
                ->where(fn (Builder $q) => $q->where('s.failed_attempts', '>', 0)->orWhereHas('manualBlocks', fn ($b) => $b->active())))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('status')->badge()
                    ->state(fn (User $record): string => $record->is_blocked ? 'Manually blocked' : (($record->locked_until && now()->lt($record->locked_until)) ? 'Locked' : 'Failed attempts'))
                    ->color(fn (string $state): string => match ($state) {
                        'Manually blocked' => 'danger', 'Locked' => 'warning', default => 'gray'
                    }),
                TextColumn::make('failed_attempts')->label('Failed attempts')->numeric()->sortable(),
                TextColumn::make('first_failed_at')->label('First failure')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('last_failed_at')->label('Latest failure')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('locked_until')->label('Lockout until')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('block_expires_at')->label('Block until')->placeholder(fn (User $record) => $record->is_blocked ? 'Until unblocked' : '-')->dateTime('d-m-Y H:i', config('audit.display_timezone')),
                TextColumn::make('recent_ips_json')->label('Recent IP addresses')
                    ->state(fn (User $record): string => collect(json_decode((string) $record->recent_ips_json, true) ?: [])->pluck('ip')->implode(', ')),
            ])
            ->defaultSort('last_failed_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(['locked' => 'Locked', 'blocked' => 'Manually blocked', 'failed' => 'Failed attempts, not locked'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'locked' => $query->where('s.locked_until', '>', now()),
                        'blocked' => $query->whereHas('manualBlocks', fn ($q) => $q->active()),
                        'failed' => $query->where('s.failed_attempts', '>', 0)->where(fn ($q) => $q->whereNull('s.locked_until')->orWhere('s.locked_until', '<=', now())),
                        default => $query,
                    }),
                SelectFilter::make('attempts')->label('Failed attempts')->options(['3' => '3 or more', '5' => '5 or more', '8' => '8 or more', '10' => '10 or more'])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->where('s.failed_attempts', '>=', (int) $data['value']) : $query),
            ])
            ->recordActions([
                Action::make('history')->icon(Heroicon::OutlinedClock)->color('gray')->modalHeading(fn (User $record) => "Security history of {$record->name}")
                    ->modalContent(fn (User $record) => view('filament.pages.security.history', ['user' => $record]))->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('4xl'),
                Action::make('unlock')->icon(Heroicon::OutlinedLockOpen)->requiresConfirmation()->modalDescription('Ends the automatic lockout. The failed attempt counter stays, so the next wrong password locks the account for longer.')
                    ->visible(fn (User $record) => auth()->user()->can('security.unlock') && $record->locked_until && now()->lt($record->locked_until))
                    ->action(fn (User $record) => $this->done(fn () => SecurityAdmin::unlock(auth()->user(), $record), 'Lockout removed')),
                Action::make('resetAttempts')->label('Reset attempts')->icon(Heroicon::OutlinedArrowPath)->requiresConfirmation()->modalDescription('Sets the failed attempt counter to zero and removes the automatic lockout.')
                    ->visible(fn (User $record) => auth()->user()->can('security.reset-attempts') && $record->failed_attempts > 0)
                    ->action(fn (User $record) => $this->done(fn () => SecurityAdmin::resetAttempts(auth()->user(), $record), 'Failed attempts reset')),
                Action::make('block')->icon(Heroicon::OutlinedNoSymbol)->color('danger')->requiresConfirmation()
                    ->modalDescription('The account is signed out everywhere and cannot sign in. A password reset does not remove the block. The account owner is notified by email.')
                    ->visible(fn (User $record) => auth()->user()->can('security.block') && ! $record->is_blocked)
                    ->schema([
                        Textarea::make('reason')->required()->maxLength(500),
                        Radio::make('duration')->options(['indefinite' => 'Until manually unblocked', 'until' => 'Until a date and time'])->default('indefinite')->live()->required(),
                        DateTimePicker::make('until')->minDate(now())->visible(fn ($get) => $get('duration') === 'until')->required(fn ($get) => $get('duration') === 'until'),
                    ])
                    ->action(fn (User $record, array $data) => $this->done(fn () => SecurityAdmin::blockAccount(auth()->user(), $record, $data['reason'], $data['duration'] === 'until' ? CarbonImmutable::parse($data['until']) : null), 'Account blocked')),
                Action::make('unblock')->icon(Heroicon::OutlinedCheckCircle)->color('success')->requiresConfirmation()
                    ->visible(fn (User $record) => auth()->user()->can('security.unblock') && $record->is_blocked)
                    ->schema([Textarea::make('reason')->maxLength(500)])
                    ->action(fn (User $record, array $data) => $this->done(fn () => SecurityAdmin::unblockAccount(auth()->user(), $record, $data['reason'] ?? null), 'Account unblocked')),
            ]);
    }

    private function done(\Closure $action, string $title): void
    {
        $action();

        Notification::make()->title($title)->success()->send();
    }
}
