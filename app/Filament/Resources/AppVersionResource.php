<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AppVersionResource\Pages;
use App\Models\AppVersion;
use App\Rules\ApkFile;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * 内部 App（Android）版本发布后台。
 *
 * 业务隔离：仅管理 app_versions 表，与居民回收、内部回收记录、回收箱巡检无关。
 */
class AppVersionResource extends Resource
{
    protected static ?string $model = AppVersion::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-up-circle';

    protected static ?string $navigationLabel = 'App 版本管理';

    protected static ?string $modelLabel = 'App 版本';

    protected static ?string $pluralModelLabel = 'App 版本管理';

    protected static ?string $navigationGroup = '系统管理';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('版本信息')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('version_name')
                            ->label('版本号')
                            ->placeholder('例如 1.0.5')
                            ->required()
                            ->maxLength(50),

                        Forms\Components\TextInput::make('version_code')
                            ->label('构建号')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->placeholder('例如 5')
                            ->hint('必须严格递增，且与 Flutter pubspec.yaml 中 + 后的数字一致'),

                        Forms\Components\FileUpload::make('apk_path')
                            ->label('APK 安装包')
                            ->disk('public')
                            ->directory('apks')
                            ->preserveFilenames()
                            ->maxSize(102400) // 100MB
                            // Linux/PHP 对 .apk 的 MIME 识别常为 zip / java-archive / octet-stream，
                            // 不能只限制单一 MIME，故放行常见几种；再用自定义规则校验扩展名为 .apk
                            ->acceptedFileTypes([
                                'application/vnd.android.package-archive',
                                'application/zip',
                                'application/java-archive',
                                'application/octet-stream',
                            ])
                            ->rules([new ApkFile()])
                            ->required()
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('release_notes')
                            ->label('更新说明')
                            ->placeholder('填写本次更新内容，将展示给司机')
                            ->rows(4)
                            ->columnSpanFull(),

                        Forms\Components\Toggle::make('is_force')
                            ->label('强制更新')
                            ->default(false)
                            ->hint('开启后司机必须更新才能继续使用'),

                        Forms\Components\Toggle::make('is_active')
                            ->label('启用发布')
                            ->default(true)
                            ->hint('关闭后接口不下发该版本，便于紧急撤回'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('version_name')
                    ->label('版本号')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('version_code')
                    ->label('构建号')
                    ->sortable()
                    ->badge(),
                Tables\Columns\TextColumn::make('file_size_mb')
                    ->label('文件大小')
                    ->placeholder('—')
                    ->sortable(query: fn ($query) => $query->orderBy('file_size')),
                Tables\Columns\IconColumn::make('is_force')
                    ->label('强制更新')
                    ->boolean(),
                Tables\Columns\ToggleColumn::make('is_active')
                    ->label('启用状态'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('发布时间')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('version_code', 'desc')
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('启用状态'),
                Tables\Filters\TernaryFilter::make('is_force')
                    ->label('强制更新'),
            ])
            ->actions([
                Tables\Actions\Action::make('download')
                    ->label('下载 APK')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->url(fn (AppVersion $record): string => $record->download_url)
                    ->openUrlInNewTab()
                    ->visible(fn (AppVersion $record): bool => $record->download_url !== ''),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListAppVersions::route('/'),
            'create' => Pages\CreateAppVersion::route('/create'),
            'edit'   => Pages\EditAppVersion::route('/{record}/edit'),
        ];
    }
}
