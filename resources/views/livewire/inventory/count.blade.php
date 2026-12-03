@php
    use App\View\Format;
@endphp
<div>
    <x-page-header title="Stock count" description="Type what is on the shelf. Leave a row blank if you did not count it; type 0 if the shelf is empty. Only the differences are posted, as one stock count correction dated today.">
        <x-slot:actions>
            <x-button variant="secondary" size="sm" href="/inventory">Back to inventory</x-button>
            <x-button variant="secondary" size="sm" href="/inventory/count/sheet">Print count sheet</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($lines === [])
        <x-empty-state title="No stock-tracked stock items yet" description="Add a stock item first, then come back to count it.">
            <x-slot:action><x-button href="/products/new">Add a stock item</x-button></x-slot:action>
        </x-empty-state>
    @else
        {{-- Enter in a box moves to the next box, as typing a paper sheet expects; only the button posts. --}}
        <form wire:submit="save" class="space-y-4" novalidate
              x-data x-on:keydown.enter="if ($event.target.matches('input')) { $event.preventDefault(); const boxes = [...$el.querySelectorAll('input:not([disabled])')]; (boxes[boxes.indexOf($event.target) + 1] ?? $event.target).focus(); }">
            @error('form')<x-alert tone="danger">{{ $message }}</x-alert>@enderror
            @if ($notice)<x-alert tone="success">{{ $notice }}</x-alert>@endif

            <p class="text-sm text-content-muted">Type each shelf as you count it. A product's books figure is fixed the moment you type its count, so sales before or after that do not change its difference. Counted on paper first? Keep the till closed until the count is posted. Finish in one sitting: nothing is kept if you leave this page.</p>

            <x-table>
                <x-slot:head>
                    <x-th>Product</x-th>
                    <x-th numeric>Books</x-th>
                    <x-th numeric>Cartons</x-th>
                    <x-th numeric>Loose</x-th>
                    <x-th numeric>Difference</x-th>
                    <x-th numeric>Value of extra stock</x-th>
                </x-slot:head>
                @foreach ($lines as $line)
                    @php $p = $line['product']; $id = $p['id']; @endphp
                    <tr class="border-b border-line last:border-0" wire:key="count-{{ $id }}">
                        <x-td>
                            <span class="font-medium text-content">{{ $p['name'] }}</span>
                            <span class="block text-xs text-content-muted">{{ $p['categoryName'] ?? 'No category' }}{{ $p['altUnit'] && $p['altFactor'] ? ' · '.$p['altUnit'].' of '.\App\Domain\Quantity::format($p['altFactor']) : '' }}</span>
                        </x-td>
                        <x-td class="tabular whitespace-nowrap text-right text-content-muted">{{ Format::qty($line['books'], $p['unit']) }}</x-td>
                        <x-td class="w-28 text-right">
                            @if ($p['altUnit'] && $p['altFactor'])
                                <x-input amount id="cartons-{{ $id }}" wire:model.blur="rows.{{ $id }}.cartons" aria-label="{{ $p['name'] }}: cartons counted" />
                            @endif
                        </x-td>
                        <x-td class="w-28 text-right">
                            <x-input amount id="loose-{{ $id }}" wire:model.blur="rows.{{ $id }}.loose" aria-label="{{ $p['name'] }}: {{ $p['unit'] }} counted" />
                        </x-td>
                        <x-td class="tabular whitespace-nowrap text-right">
                            @if ($line['difference'] === null)
                                <span class="text-content-subtle">Not counted</span>
                            @elseif ($line['difference'] === 0)
                                <span class="text-content-muted">Matches</span>
                            @else
                                <span @class(['text-danger' => $line['difference'] < 0, 'text-content' => $line['difference'] > 0])>{{ $line['difference'] > 0 ? '+' : '' }}{{ Format::qty($line['difference'], $p['unit']) }}</span>
                            @endif
                        </x-td>
                        <x-td class="w-36 text-right">
                            @if ($line['needsValue'])
                                <x-input amount id="value-{{ $id }}" wire:model.blur="rows.{{ $id }}.value" placeholder="0.00" aria-label="{{ $p['name'] }}: value of the extra stock" />
                            @elseif ($line['difference'] !== null && $line['difference'] > 0)
                                <span class="text-xs text-content-muted">At average cost</span>
                            @endif
                        </x-td>
                    </tr>
                @endforeach
            </x-table>

            <div class="flex justify-end">
                <x-button type="submit" wire:loading.attr="disabled">Post the differences</x-button>
            </div>
        </form>
    @endif
</div>
