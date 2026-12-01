<?php

namespace App\Filament\Resources\Vouchers\Tables;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Voucher;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class VouchersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('paidOrders')->with('courses'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->weight('bold')
                    ->searchable()
                    ->copyable()
                    ->description(fn (Voucher $record) => $record->label),

                TextColumn::make('amount')
                    ->label('Potongan')
                    ->formatStateUsing(fn (Voucher $record) => $record->amountLabel())
                    ->description(fn (Voucher $record) => collect([
                        $record->max_discount ? 'maks Rp'.number_format($record->max_discount, 0, ',', '.') : null,
                        $record->min_subtotal ? 'min Rp'.number_format($record->min_subtotal, 0, ',', '.') : null,
                    ])->filter()->implode(', ') ?: null),

                TextColumn::make('courses')
                    ->label('Kelas')
                    ->state(fn (Voucher $record) => $record->courses->pluck('title')->implode(', ') ?: 'Semua kelas')
                    ->wrap()
                    ->limit(40),

                TextColumn::make('paid_orders_count')
                    ->label('Terpakai')
                    ->formatStateUsing(fn (Voucher $record) => $record->paid_orders_count.($record->quota ? ' / '.$record->quota : ''))
                    ->color(fn (Voucher $record) => $record->quota && $record->paid_orders_count >= $record->quota ? 'danger' : null)
                    ->description('pesanan lunas'),

                TextColumn::make('ends_at')
                    ->label('Berlaku')
                    ->state(fn (Voucher $record) => match (true) {
                        $record->ends_at?->isPast() => 'Berakhir '.$record->ends_at->timezone(config('app.display_timezone'))->format('d M Y'),
                        $record->ends_at !== null => 'Sampai '.$record->ends_at->timezone(config('app.display_timezone'))->format('d M Y H:i'),
                        $record->starts_at?->isFuture() => 'Mulai '.$record->starts_at->timezone(config('app.display_timezone'))->format('d M Y'),
                        default => 'Tanpa batas waktu',
                    })
                    ->color(fn (Voucher $record) => $record->ends_at?->isPast() ? 'danger' : null),

                TextColumn::make('link')
                    ->label('Tautan checkout')
                    ->state(function (Voucher $record) {
                        $course = $record->courses->first() ?? Course::where('status', CourseStatus::Published)->orderBy('id')->first();

                        return $course ? $record->checkoutUrl($course->slug) : null;
                    })
                    ->limit(24)
                    ->copyable()
                    ->copyMessage('Tautan tersalin')
                    ->tooltip('Salin tautan checkout dengan kode ini terisi')
                    ->toggleable(),

                ToggleColumn::make('show_at_checkout')->label('Di checkout')->toggleable(),
                ToggleColumn::make('is_active')->label('Aktif'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
