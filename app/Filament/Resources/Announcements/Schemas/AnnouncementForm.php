<?php

declare(strict_types=1);

namespace Modules\Announcement\Filament\Resources\Announcements\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

final class AnnouncementForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Announcement Details')
                    ->schema([
                        TextInput::make('title')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (callable $set, ?string $state) => $set('slug', Str::slug($state ?? ''))),
                        TextInput::make('slug')
                            ->required()
                            ->unique(ignoreRecord: true),
                        RichEditor::make('content')
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Settings')
                    ->schema([
                        Select::make('type')
                            ->options([
                                'info' => 'Information',
                                'warning' => 'Warning',
                                'danger' => 'Critical',
                                'success' => 'Success',
                                'maintenance' => 'Maintenance',
                                'enrollment' => 'Enrollment',
                                'update' => 'Update',
                            ])
                            ->default('info')
                            ->required(),
                        Select::make('priority')
                            ->options([
                                'urgent' => 'Urgent',
                                'high' => 'High',
                                'medium' => 'Medium',
                                'low' => 'Low',
                            ])
                            ->default('medium')
                            ->required(),
                        Select::make('status')
                            ->options([
                                'draft' => 'Draft',
                                'published' => 'Published',
                                'archived' => 'Archived',
                            ])
                            ->default('draft')
                            ->required(),
                        Toggle::make('is_global')
                            ->label('Global Announcement')
                            ->helperText('Show to all users on dashboards and portal pages')
                            ->default(true),
                        Select::make('visibility_scope')
                            ->options([
                                'global' => 'Global',
                                'authenticated_only' => 'Authenticated users only',
                                'guest_only' => 'Guests only',
                                'role_based' => 'Role based',
                            ])
                            ->default('global')
                            ->required(),
                        Select::make('audience_roles')
                            ->multiple()
                            ->options([
                                'guest' => 'Guest',
                                'authenticated' => 'Authenticated',
                                'admin' => 'Admin',
                                'student' => 'Student',
                                'faculty' => 'Faculty',
                            ])
                            ->helperText('Optional. Leave empty to allow all roles for the selected visibility scope.'),
                        Select::make('display_locations')
                            ->multiple()
                            ->options([
                                'all' => 'All pages',
                                'login' => 'Login page',
                                'signup' => 'Signup page',
                                'enrollment' => 'Enrollment page',
                                'home' => 'Public home page',
                                'website' => 'School website',
                                'admin_layout' => 'Admin layouts',
                                'student_layout' => 'Student layouts',
                                'faculty_layout' => 'Faculty layouts',
                            ])
                            ->default(['all'])
                            ->helperText('Where this announcement should be shown.'),
                        Select::make('display_mode')
                            ->options([
                                'banner' => 'Banner',
                                'toast' => 'Toast',
                                'modal' => 'Modal',
                            ])
                            ->default('banner')
                            ->required(),
                        Toggle::make('requires_acknowledgment')
                            ->default(false),
                        TextInput::make('link')
                            ->maxLength(255)
                            ->rule('regex:/^(\/|https?:\/\/).+/')
                            ->helperText('Use a full URL (https://...) or an internal path (/enrollment).'),
                        TextInput::make('action_label')
                            ->maxLength(80)
                            ->helperText('Optional button text shown when link is present.'),
                    ])
                    ->columns(2),

                Section::make('Scheduling')
                    ->schema([
                        DateTimePicker::make('published_at')
                            ->label('Publish At')
                            ->helperText('Leave empty to publish immediately'),
                        DateTimePicker::make('expires_at')
                            ->label('Expires At')
                            ->helperText('Leave empty for no expiration'),
                    ])
                    ->columns(2),
            ]);
    }
}
