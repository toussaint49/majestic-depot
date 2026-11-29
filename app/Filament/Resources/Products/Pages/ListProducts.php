<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\CatalogueImporter;
use App\Services\CatalogueImportFailed;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')->label('Importer un catalogue')->icon(Heroicon::OutlinedArrowUpTray)->color('gray')
                ->visible(fn () => auth()->user()->can('create', Product::class))
                ->modalDescription('Fichier CSV préparé par Claude (emballages, produits, prix, vides, fournisseurs, clients). Rejouable sans doublon : les éléments existants sont mis à jour.')
                ->schema([
                    FileUpload::make('file')->label('Fichier CSV')->required()->storeFiles(false)
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])->maxSize(2048),
                ])
                ->action(function (array $data) {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];
                    try {
                        $report = app(CatalogueImporter::class)->import(CatalogueImporter::parseCsv($file->get()));
                        $summary = collect($report['created'])->map(fn ($n, $k) => "$n $k créés")
                            ->merge(collect($report['updated'])->map(fn ($n, $k) => "$n $k mis à jour"))->implode(', ');
                        Notification::make()->success()->title('Catalogue importé')->body($summary ?: 'Rien à importer.')->persistent()->send();
                    } catch (CatalogueImportFailed|InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Import refusé')->body(nl2br(e($e->getMessage())))->persistent()->send();
                    }
                }),
            CreateAction::make(),
        ];
    }
}
