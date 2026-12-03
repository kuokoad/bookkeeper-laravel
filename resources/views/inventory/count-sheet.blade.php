@php
    use App\Domain\Quantity;
@endphp
<x-layouts::app title="Stock count sheet">
    <div class="mx-auto max-w-4xl">
        <div class="no-print mb-4 flex items-center justify-between gap-2">
            <x-button variant="secondary" size="sm" href="/inventory/count">Back to stock count</x-button>
            <x-button size="sm" x-data x-on:click="window.print()">Print</x-button>
        </div>

        <article class="rounded-xl border border-line bg-surface-raised p-6 text-sm">
            <header class="flex flex-wrap items-start justify-between gap-4 border-b border-line pb-4">
                <div class="min-w-0">
                    <p class="text-lg font-semibold text-content">{{ $settings->business_name ?? 'NunaBooks' }}</p>
                    <p class="text-content-muted">Stock count sheet, @date($today)</p>
                </div>
                <div class="text-right text-content">
                    <p>Counted by ______________________</p>
                    <p class="mt-2 text-xs text-content-muted">Leave a row blank if you did not count it. Write 0 if the shelf is empty.</p>
                </div>
            </header>

            <table class="w-full">
                <thead>
                    <tr class="border-b border-line text-left text-xs uppercase tracking-wider text-content-muted">
                        <th class="py-3 font-semibold">Product</th>
                        <th class="py-3 font-semibold">SKU</th>
                        <th class="py-3 font-semibold">Unit</th>
                        <th class="py-3 font-semibold">Carton</th>
                        <th class="w-24 py-3 text-right font-semibold">Cartons</th>
                        <th class="w-24 py-3 text-right font-semibold">Loose</th>
                    </tr>
                </thead>
                <tbody>
                    @php $category = false; @endphp
                    @foreach ($products as $product)
                        @if ($product['categoryName'] !== $category)
                            @php $category = $product['categoryName']; @endphp
                            <tr class="border-b border-line"><td colspan="6" class="pt-4 pb-1 text-xs font-semibold uppercase tracking-wider text-content-muted">{{ $category ?? 'No category' }}</td></tr>
                        @endif
                        <tr class="border-b border-line" data-product="{{ $product['id'] }}">
                            <td class="py-2.5 text-content">{{ $product['name'] }}</td>
                            <td class="py-2.5 text-content-muted">{{ $product['sku'] }}</td>
                            <td class="py-2.5 text-content-muted">{{ $product['unit'] }}</td>
                            <td class="py-2.5 text-content-muted">{{ $product['altUnit'] && $product['altFactor'] ? $product['altUnit'].' of '.Quantity::format($product['altFactor']) : '' }}</td>
                            <td class="py-2.5 text-right">{{ $product['altUnit'] && $product['altFactor'] ? '________' : '' }}</td>
                            <td class="py-2.5 text-right">________</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </article>
    </div>
</x-layouts::app>
