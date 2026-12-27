<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\Ai\AiSettings;
use App\Services\Ai\Claude;
use App\Services\Ai\OpenAi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Claude or GPT for AI Pitcar Academy: the GPT key and model, which AI the
 * class tutor uses, the team's default, and the students' daily motion limit.
 * Saved in app_settings; the GPT key is stored encrypted.
 */
class AiSettingsPage extends Page
{
    protected static ?string $title = 'AI Pitcar Academy';

    protected static ?string $slug = 'pengaturan/ai-pitcar-academy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    public ?array $data = [];

    // Keys and the AI students talk to cost money and shape answers: admins only.
    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'openai_key' => '',
            'openai_model' => AiSettings::openaiModel(),
            'student_provider' => AiSettings::studentProvider(),
            'admin_provider' => AiSettings::adminProvider(),
            'student_motion_limit' => AiSettings::studentMotionLimit(),
            'image_model' => AiSettings::imageModel(),
            'image_quality' => AiSettings::imageQuality(),
            'image_daily_limit' => AiSettings::imageDailyLimit(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $providers = ['claude' => 'Claude', 'gpt' => 'GPT'];

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Claude')
                    ->description($this->claudeStatus())
                    ->schema([
                        Text::make('Kunci dan model Claude diatur di .env server (ANTHROPIC_API_KEY, AI_MODEL).'),
                    ]),
                Section::make('GPT')
                    ->description($this->gptStatus())
                    ->columns(2)
                    ->schema([
                        TextInput::make('openai_key')
                            ->label('Kunci OpenAI')
                            ->password()->revealable()
                            ->autocomplete('off')
                            ->helperText(AiSettings::openaiKeySaved() ? 'Sudah tersimpan. Kosongkan untuk tetap memakai kunci lama.' : 'Disimpan terenkripsi. Kosong: memakai OPENAI_API_KEY di .env bila ada.')
                            ->maxLength(300),
                        TextInput::make('openai_model')
                            ->label('Model GPT')
                            ->helperText('Nama model persis seperti di akun OpenAI. Diperiksa ke OpenAI saat disimpan.')
                            ->maxLength(80),
                    ]),
                Section::make('Siapa yang menjawab')
                    ->columns(2)
                    ->schema([
                        Radio::make('student_provider')
                            ->label('Asisten belajar siswa')
                            ->options($providers)
                            ->helperText('Dipakai untuk semua siswa. Bila yang dipilih belum punya kunci, yang lain dipakai.')
                            ->required(),
                        Radio::make('admin_provider')
                            ->label('Bawaan AI untuk tim')
                            ->options($providers)
                            ->helperText('Tim tetap bisa memilih Claude atau GPT per pertanyaan di halaman AI Pitcar Academy.')
                            ->required(),
                    ]),
                Section::make('Poster (model gambar OpenAI)')
                    ->description($this->posterStatus())
                    ->columns(3)
                    ->schema([
                        TextInput::make('image_model')
                            ->label('Model gambar')
                            ->helperText('Nama model gambar persis seperti di akun OpenAI. Kosong: poster mati. Memakai kunci OpenAI di atas.')
                            ->maxLength(80),
                        Select::make('image_quality')
                            ->label('Kualitas')
                            ->options(AiSettings::IMAGE_QUALITIES)
                            ->helperText('Makin tinggi makin tajam dan makin mahal per poster.')
                            ->selectablePlaceholder(false)
                            ->required(),
                        TextInput::make('image_daily_limit')
                            ->label('Maks. poster per orang per hari')
                            ->helperText('0 berarti tanpa batas.')
                            ->numeric()->minValue(0)->maxValue(200)->required(),
                    ]),
                Section::make('Motion siswa')
                    ->schema([
                        TextInput::make('student_motion_limit')
                            ->label('Maks. motion per siswa per hari')
                            ->helperText('Tombol Lihat sebagai motion di jawaban AI. 0 mematikan tombolnya.')
                            ->numeric()->minValue(0)->maxValue(50)->required(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Simpan')->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $key = trim((string) ($data['openai_key'] ?? ''));
        $model = trim((string) ($data['openai_model'] ?? ''));

        // Checked before saving, so a wrong key or model never reaches students.
        if (($key !== '' || $model !== AiSettings::openaiModel()) && $model !== '') {
            $why = app(OpenAi::class)->checkKey($key !== '' ? $key : AiSettings::openaiKey(), $model);
            if ($why !== null) {
                Notification::make()->danger()->title('GPT belum disimpan')->body($why)->send();

                return;
            }
        }

        $imageModel = trim((string) ($data['image_model'] ?? ''));
        if ($imageModel !== '' && ($imageModel !== AiSettings::imageModel() || $key !== '')) {
            $why = app(OpenAi::class)->checkKey($key !== '' ? $key : AiSettings::openaiKey(), $imageModel);
            if ($why !== null) {
                Notification::make()->danger()->title('Model gambar belum disimpan')->body(str_replace('model GPT', 'model gambar', $why))->send();

                return;
            }
        }

        if ($key !== '') {
            AppSetting::putSecret('ai.openai_key', $key);
        }
        AppSetting::put('ai.image_model', $imageModel);
        AppSetting::put('ai.image_quality', array_key_exists((string) $data['image_quality'], AiSettings::IMAGE_QUALITIES) ? $data['image_quality'] : 'medium');
        AppSetting::put('ai.image_daily_limit', (string) max(0, (int) $data['image_daily_limit']));
        AppSetting::put('ai.openai_model', $model);
        AppSetting::put('ai.student_provider', $data['student_provider']);
        AppSetting::put('ai.admin_provider', $data['admin_provider']);
        AppSetting::put('ai.student_motion_limit', (string) max(0, (int) $data['student_motion_limit']));

        $this->data['openai_key'] = '';
        Notification::make()->success()->title('Pengaturan AI tersimpan')->send();
    }

    private function claudeStatus(): string
    {
        return app(Claude::class)->configured() ? 'Siap. Model: '.AiSettings::claudeModel().'.' : 'Belum aktif: ANTHROPIC_API_KEY belum diisi.';
    }

    private function posterStatus(): string
    {
        return match (true) {
            AiSettings::imageReady() => 'Siap. Model: '.AiSettings::imageModel().'. Tim bisa minta poster di halaman AI Pitcar Academy.',
            AiSettings::openaiKey() === '' => 'Belum aktif: kunci OpenAI belum diisi.',
            default => 'Belum aktif: model gambar belum diisi.',
        };
    }

    private function gptStatus(): string
    {
        return match (true) {
            app(OpenAi::class)->configured() => 'Siap. Model: '.AiSettings::openaiModel().'.',
            AiSettings::openaiKey() === '' => 'Belum aktif: kunci OpenAI belum diisi.',
            default => 'Belum aktif: nama model GPT belum diisi.',
        };
    }
}
