<?php

namespace App\Filament\Reports\Widgets;

use App\Filament\Reports\Concerns\UsesReportPeriod;
use App\Support\Reports\LinkReportMetrics;
use App\Support\Reports\ReportMetrics;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Collection;

/**
 * Kampanye ber-UTM (iklan email, tautan promosi, bio Instagram ber-UTM): kunjungan halaman yang membawa utm_source,
 * klik tombol beli, dan CTR. UTM diingat selama sesi, jadi klik tetap terhitung walau pengunjung pindah halaman dulu.
 */
class UtmCampaignsTable extends TableWidget
{
    use UsesReportPeriod;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 2];

    protected static bool $isLazy = false;

    public function table(Table $table): Table
    {
        $columns = ['source' => 'Sumber', 'medium' => 'Medium', 'campaign' => 'Kampanye', 'visits' => 'Kunjungan', 'clicks' => 'Klik', 'ctr' => 'CTR', 'content' => 'Rincian content'];

        return $table
            ->heading('Kampanye & tautan promosi (UTM)')
            ->description('Kunjungan dan klik dari tautan yang diberi utm_source, mis. ?utm_source=nopa&utm_medium=email&utm_campaign=tender. CTR = klik ÷ kunjungan.')
            ->records(fn () => $this->rows()->all())
            ->paginated(false)
            ->emptyStateHeading('Belum ada kunjungan ber-UTM')
            ->emptyStateDescription('Tambahkan ?utm_source=…&utm_campaign=… pada tautan yang dibagikan di email, Instagram, WhatsApp, atau iklan.')
            ->emptyStateIcon('heroicon-o-link')
            ->headerActions([$this->exportAction('kampanye-utm', $columns, fn () => $this->rows()->map(fn (array $row) => [
                ...$row,
                'content' => implode('; ', $row['content_lines']),
            ]))])
            ->columns([
                TextColumn::make('source')->label('Sumber')->weight('medium'),
                TextColumn::make('medium')->label('Medium')->color('gray'),
                TextColumn::make('campaign')->label('Kampanye')->color('gray')->wrap(),
                TextColumn::make('visits')->label('Kunjungan')->numeric()->alignEnd(),
                TextColumn::make('clicks')->label('Klik')->numeric()->alignEnd()->weight('bold'),
                TextColumn::make('ctr')->label('CTR')->alignEnd()->weight('medium'),
                TextColumn::make('content_lines')->label('Rincian content')->listWithLineBreaks()->color('gray')->size('xs')->placeholder('—'),
            ]);
    }

    /** @return Collection<string, array<string, mixed>> baris tabel: CTR terformat dan rincian utm_content per baris teks */
    private function rows(): Collection
    {
        return ReportMetrics::utmCampaigns($this->period())->map(fn (array $row) => [
            ...$row,
            'ctr' => LinkReportMetrics::formatCtr($row['ctr']),
            // Rincian hanya bila kampanye memakai utm_content (posisi banner, grup pelanggan)
            'content_lines' => collect($row['contents'])->contains(fn (array $c) => $c['content'] !== '—')
                ? collect($row['contents'])->map(fn (array $c) => "{$c['content']}: {$c['visits']} kunjungan · {$c['clicks']} klik · ".LinkReportMetrics::formatCtr($c['ctr']))->all()
                : [],
        ]);
    }
}
