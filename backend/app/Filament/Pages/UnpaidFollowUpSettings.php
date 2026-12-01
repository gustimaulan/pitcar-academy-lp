<?php

namespace App\Filament\Pages;

use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Voucher;
use App\Services\Lms\FollowUpSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Switches for the automatic messages to buyers who ordered and did not pay:
 * one an hour after the order, one a day after, each by email and WhatsApp.
 */
class UnpaidFollowUpSettings extends Page
{
    protected static ?string $title = 'Follow-up pesanan belum dibayar';

    protected static ?string $slug = 'pengaturan/follow-up-pesanan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $data = [];

        foreach (OrderFollowUp::STEPS as $step) {
            foreach (OrderFollowUp::CHANNELS as $channel) {
                $data["{$step}_{$channel}"] = FollowUpSettings::enabled($step, $channel);
            }

            $data["{$step}_voucher"] = FollowUpSettings::voucherId($step);
            $data["{$step}_template"] = FollowUpSettings::template($step);
        }

        $data['1d_template_voucher'] = FollowUpSettings::template(OrderFollowUp::STEP_1D, true);

        $this->form->fill($data);
    }

    public function form(Schema $schema): Schema
    {
        $vouchers = fn () => Voucher::where('is_active', true)->orderByDesc('id')->get()
            ->mapWithKeys(fn (Voucher $v) => [$v->id => $v->code.' ('.$v->amountLabel().', '.$v->label.')'])->all();

        $step = fn (string $key, string $heading, string $description) => Section::make($heading)
            ->description($description)
            ->columns(2)
            ->schema([
                Toggle::make("{$key}_email")->label('Kirim email'),
                Toggle::make("{$key}_whatsapp")->label('Kirim WhatsApp'),
                Select::make("{$key}_voucher")
                    ->label('Voucher yang ditawarkan')
                    ->options($vouchers)
                    ->placeholder('Tanpa voucher')
                    ->helperText('Kalau voucher sudah tidak berlaku untuk pesanan itu, pesan dikirim tanpa voucher.')
                    ->columnSpanFull(),
                TextInput::make("{$key}_template")
                    ->label($key === '1d' ? 'Template WhatsApp (tanpa voucher)' : 'Template WhatsApp')
                    ->maxLength(100)
                    ->helperText('Nama template yang sudah disetujui Meta. Teks usulan ada di docs/followup-whatsapp-templates.md.'),
                ...($key === '1d' ? [
                    TextInput::make('1d_template_voucher')
                        ->label('Template WhatsApp (dengan voucher)')
                        ->maxLength(100),
                ] : []),
            ]);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Status')
                    ->description($this->status()),
                $step('1h', '1 jam setelah pesanan', 'Pengingat ramah. Disarankan tanpa voucher.'),
                $step('1d', '1 hari setelah pesanan', 'Pengingat kedua, bisa dengan voucher. Tidak dikirim kalau pesanan sudah lebih dari 3 hari.'),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Simpan')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $wasOn = FollowUpSettings::anyEnabled();

        foreach (OrderFollowUp::STEPS as $step) {
            foreach (OrderFollowUp::CHANNELS as $channel) {
                FollowUpSettings::setEnabled($step, $channel, (bool) ($data["{$step}_{$channel}"] ?? false));
            }

            FollowUpSettings::setVoucherId($step, filled($data["{$step}_voucher"] ?? null) ? (int) $data["{$step}_voucher"] : null);
            FollowUpSettings::setTemplate($step, false, $data["{$step}_template"] ?? null);
        }

        FollowUpSettings::setTemplate(OrderFollowUp::STEP_1D, true, $data['1d_template_voucher'] ?? null);

        // Switching it on counts as going live: orders placed before now are never messaged.
        if (! $wasOn && FollowUpSettings::anyEnabled()) {
            FollowUpSettings::resetLiveSince();
        }

        Notification::make()->success()->title('Pengaturan follow-up tersimpan')->send();
    }

    private function status(): string
    {
        $since = FollowUpSettings::liveSince();
        $recovered = Order::recoveredByFollowUp()->count();
        $sent = OrderFollowUp::where('status', 'sent')->count();

        return (FollowUpSettings::anyEnabled() ? 'Aktif.' : 'Semua mati.')
            .($since ? ' Hanya pesanan setelah '.$since->setTimezone(config('app.display_timezone'))->format('d M Y H:i').' WIB yang di-follow up.' : '')
            ." Pesan terkirim: {$sent}. Pesanan yang akhirnya dibayar setelah follow-up: {$recovered}.";
    }
}
