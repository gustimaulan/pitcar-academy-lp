<?php

namespace App\Filament\Resources\Vouchers\Schemas;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Voucher;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class VoucherForm
{
    public static function configure(Schema $schema): Schema
    {
        $tz = config('app.display_timezone');

        return $schema->components([
            Section::make('Voucher')
                ->columns(2)
                ->schema([
                    TextInput::make('code')
                        ->label('Kode')
                        ->required()
                        ->maxLength(40)
                        ->regex('/^[A-Za-z0-9_-]+$/')
                        ->validationMessages(['regex' => 'Pakai huruf, angka, strip atau garis bawah saja, tanpa spasi.'])
                        ->unique(ignoreRecord: true)
                        ->dehydrateStateUsing(fn (?string $state) => mb_strtoupper(trim((string) $state)))
                        ->helperText('Disimpan huruf besar. Pembeli boleh mengetik huruf kecil.'),

                    TextInput::make('label')
                        ->label('Teks untuk pembeli')
                        ->required()
                        ->maxLength(120)
                        ->placeholder('Diskon pembeli baru')
                        ->helperText('Tampil di halaman checkout dan di pesan follow-up.'),

                    Select::make('type')
                        ->label('Jenis potongan')
                        ->options([Voucher::FIXED => 'Nominal (Rupiah)', Voucher::PERCENT => 'Persen'])
                        ->default(Voucher::FIXED)
                        ->required()
                        ->live(),

                    TextInput::make('amount')
                        ->label(fn ($get) => $get('type') === Voucher::PERCENT ? 'Persen potongan' : 'Potongan (Rp)')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(fn ($get) => $get('type') === Voucher::PERCENT ? 100 : 100000000)
                        ->suffix(fn ($get) => $get('type') === Voucher::PERCENT ? '%' : null),

                    TextInput::make('max_discount')
                        ->label('Batas potongan (Rp)')
                        ->numeric()
                        ->minValue(1)
                        ->visible(fn ($get) => $get('type') === Voucher::PERCENT)
                        ->helperText('Kosong berarti tanpa batas.'),

                    TextInput::make('min_subtotal')
                        ->label('Minimal belanja (Rp)')
                        ->numeric()
                        ->minValue(1)
                        ->helperText('Dihitung dari kelas utama ditambah tambahan yang dipilih. Kosong berarti tanpa minimal.'),
                ]),

            Section::make('Berlaku untuk')
                ->columns(2)
                ->schema([
                    Select::make('courses')
                        ->label('Kelas')
                        ->relationship('courses', 'title')
                        ->multiple()
                        ->preload()
                        ->placeholder('Semua kelas')
                        ->helperText('Kosong berarti berlaku untuk semua kelas.')
                        ->columnSpanFull(),

                    DateTimePicker::make('starts_at')->label('Mulai')->timezone($tz)->seconds(false),
                    DateTimePicker::make('ends_at')->label('Berakhir')->timezone($tz)->seconds(false)->after('starts_at')
                        ->helperText('Waktu WIB. Checkout dan halaman kelas menampilkan tanggal ini, dan hitung mundur di 48 jam terakhir. Kosong berarti tanpa batas waktu, jadi tidak ada batas waktu yang ditampilkan.'),

                    TextInput::make('quota')
                        ->label('Kuota')
                        ->numeric()
                        ->minValue(1)
                        ->helperText('Yang terhitung hanya pesanan yang sudah dibayar. Checkout menampilkan sisa kuotanya. Kosong berarti tanpa batas.'),

                    Toggle::make('one_per_email')
                        ->label('Satu email, satu kali pakai')
                        ->default(true),
                ]),

            Section::make('Tampilan dan status')
                ->columns(2)
                ->schema([
                    Toggle::make('is_active')->label('Aktif')->default(true),
                    Toggle::make('show_at_checkout')
                        ->label('Tampilkan di halaman checkout')
                        ->helperText('Voucher aktif terbaru yang berlaku untuk kelas itu tampil sebagai penawaran di checkout.'),
                    Textarea::make('notes')->label('Catatan internal')->rows(2)->maxLength(1000)->columnSpanFull(),

                    Textarea::make('links')
                        ->label('Tautan checkout')
                        ->rows(3)
                        ->disabled()
                        ->dehydrated(false)
                        ->visibleOn('edit')
                        ->afterStateHydrated(function (Textarea $component, ?Voucher $record) {
                            if ($record === null) {
                                return;
                            }

                            $courses = $record->courses()->exists()
                                ? $record->courses
                                : Course::where('status', CourseStatus::Published)->get();

                            $component->state($courses->map(fn (Course $c) => $c->title.': '.$record->checkoutUrl($c->slug))->implode("\n"));
                        })
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
