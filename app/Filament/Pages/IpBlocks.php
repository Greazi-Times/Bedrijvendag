<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use App\Models\IpBlock;
use App\Support\Security\SecurityAdmin;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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

/** Blocked IP addresses. A block only stops signing in; the public website stays reachable. */
class IpBlocks extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.security.ip-blocks';

    protected static ?string $slug = 'security-ip-blocks';

    protected static ?string $title = 'IP blocks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 7;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('security.ip-view') ?? false;
    }

    /** @return list<array{label: string, value: int, color: string}> */
    public function cards(): array
    {
        return [
            ['label' => 'Active blocks', 'value' => IpBlock::query()->active()->count(), 'color' => 'danger'],
            ['label' => 'Permanent', 'value' => IpBlock::query()->active()->whereNull('expires_at')->count(), 'color' => 'danger'],
            ['label' => 'Automatic', 'value' => IpBlock::query()->active()->where('source', 'automatic')->count(), 'color' => 'warning'],
            ['label' => 'Manual', 'value' => IpBlock::query()->active()->where('source', 'manual')->count(), 'color' => 'gray'],
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('blockIp')->label('Block IP address')->icon(Heroicon::OutlinedNoSymbol)->color('danger')->requiresConfirmation()
                ->modalDescription('Blocks signing in and password resets from this address. The public website stays available.')
                ->visible(fn () => auth()->user()->can('security.ip-block'))
                ->schema([
                    TextInput::make('ip')->label('IP address')->required()->rule('ip'),
                    Textarea::make('reason')->required()->maxLength(500),
                    Radio::make('duration')->options(['permanent' => 'Permanently', 'until' => 'Until a date and time'])->default('permanent')->live()->required(),
                    DateTimePicker::make('until')->minDate(now())->visible(fn ($get) => $get('duration') === 'until')->required(fn ($get) => $get('duration') === 'until'),
                ])
                ->action(function (array $data): void {
                    SecurityAdmin::blockIp(auth()->user(), $data['ip'], $data['reason'], $data['duration'] === 'until' ? CarbonImmutable::parse($data['until']) : null);
                    Notification::make()->title('IP address blocked')->success()->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $events = (new AuditLog)->getTable();

        return $table
            ->query(fn (): Builder => IpBlock::query()->select('ip_blocks.*')->with(['blockedBy'])
                ->addSelect(['events_count' => AuditLog::query()->selectRaw('count(*)')->whereColumn("{$events}.ip_address", 'ip_blocks.ip')]))
            ->columns([
                TextColumn::make('ip')->label('IP address')->searchable()->sortable()->copyable(),
                TextColumn::make('version')->label('Version')->formatStateUsing(fn (int $state) => "IPv{$state}")->sortable(),
                TextColumn::make('status')->badge()->state(fn (IpBlock $record) => $record->status())
                    ->color(fn (string $state) => $state === 'Active' ? 'danger' : 'gray'),
                TextColumn::make('severity')->badge()->formatStateUsing(fn (string $state) => __("security.severity.{$state}"))->color(fn (string $state) => in_array($state, ['critical', 'high'], true) ? 'danger' : 'warning')->sortable(),
                TextColumn::make('reason')->searchable()->wrap()->limit(80),
                TextColumn::make('source')->label('Blocked')->formatStateUsing(fn (string $state) => $state === 'manual' ? 'Manually' : 'Automatically')->sortable(),
                TextColumn::make('blockedBy.name')->label('Administrator')->placeholder('-'),
                TextColumn::make('failed_attempts')->label('Failed attempts')->numeric()->sortable(),
                TextColumn::make('targeted_accounts')->label('Accounts targeted')->numeric()->sortable(),
                TextColumn::make('events_count')->label('Security events')->numeric()->sortable(),
                TextColumn::make('first_detected_at')->label('First detected')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('last_detected_at')->label('Latest detected')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('created_at')->label('Blocked at')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
                TextColumn::make('expires_at')->label('Expires')->placeholder('Never')->dateTime('d-m-Y H:i', config('audit.display_timezone'))->sortable(),
            ])
            ->defaultSort('last_detected_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(['active' => 'Active', 'expired' => 'Expired', 'lifted' => 'Lifted'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'active' => $query->active(),
                        'expired' => $query->whereNull('unblocked_at')->where('expires_at', '<=', now()),
                        'lifted' => $query->whereNotNull('unblocked_at'),
                        default => $query,
                    }),
                SelectFilter::make('source')->options(['automatic' => 'Automatic', 'manual' => 'Manual']),
                SelectFilter::make('severity')->options(collect(['low', 'medium', 'high', 'critical'])->mapWithKeys(fn ($s) => [$s => __("security.severity.{$s}")])->all()),
                SelectFilter::make('version')->label('IP version')->options([4 => 'IPv4', 6 => 'IPv6']),
            ])
            ->recordActions([
                Action::make('events')->label('Events')->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')->modalHeading(fn (IpBlock $record) => "Security events for {$record->ip}")
                    ->modalContent(fn (IpBlock $record) => view('filament.pages.security.ip-events', ['block' => $record]))->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('4xl'),
                Action::make('unblock')->icon(Heroicon::OutlinedCheckCircle)->color('success')->requiresConfirmation()
                    ->visible(fn (IpBlock $record) => auth()->user()->can('security.ip-unblock') && $record->isActive())
                    ->schema([Textarea::make('reason')->required()->maxLength(500)])
                    ->action(function (IpBlock $record, array $data): void {
                        SecurityAdmin::unblockIp(auth()->user(), $record, $data['reason']);
                        Notification::make()->title('IP address unblocked')->success()->send();
                    }),
            ]);
    }
}
