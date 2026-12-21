<section class="card scroll-mt-20 space-y-4 p-4 sm:p-5" id="fabric">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="heading-5">{{ __('Fabric') }}</h2>
        <a href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}#fabric" class="text-sm font-semibold text-primary hover:underline">{{ $fabricPlan ? __('Open fabric plan') : __('Work out the fabric') }}</a>
    </div>
    @if (! $fabricPlan)
        <p class="text-sm text-body">{{ __('Save the fabric plan on the inquiry first. Then you can track what was received and used here.') }}</p>
    @else
        <form method="POST" action="{{ route('user.manufacturing.orders.fabric.update', $order) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <fieldset class="min-w-0 space-y-3" @disabled(! auth()->user()->can('manufacturing.production.manage'))>
                <legend class="sr-only">{{ __('Fabric') }}</legend>
                @foreach ($fabricResult['colors'] as $color)
                    @php
                        $actual = $fabricPlan->actuals[$color['color']] ?? [];
                        $received = $actual['received'] ?? null;
                        $used = $actual['used'] ?? null;
                        $format = fn (float $value): string => number_format($value, 1).' '.$fabricPlan->unit;
                        $difference = $used === null ? 0.0 : round($used - $color['buy'], 1);
                    @endphp
                    <div class="grid grid-cols-2 items-end gap-3 rounded-md border border-border-default p-3 text-sm sm:grid-cols-4">
                        <div class="col-span-2 sm:col-span-1">
                            <p class="font-semibold text-title">{{ $color['color'] ?: __('Any colour') }}</p>
                            <p class="text-body">{{ __('Planned :amount', ['amount' => $format($color['buy'])]) }}</p>
                            <input type="hidden" name="rows[{{ $loop->index }}][color]" value="{{ $color['color'] }}">
                        </div>
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Received (:unit)', ['unit' => $fabricPlan->unit]) }}</span>
                            <input type="number" min="0" step="0.01" name="rows[{{ $loop->index }}][received]" value="{{ old("rows.{$loop->index}.received", $received) }}" class="form-input form-input-sm mt-1">
                        </label>
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Used (:unit)', ['unit' => $fabricPlan->unit]) }}</span>
                            <input type="number" min="0" step="0.01" name="rows[{{ $loop->index }}][used]" value="{{ old("rows.{$loop->index}.used", $used) }}" class="form-input form-input-sm mt-1">
                        </label>
                        <div class="col-span-2 space-y-0.5 text-xs sm:col-span-1">
                            @if ($received === null)
                                <p class="text-body">{{ __('Not received yet') }}</p>
                            @elseif ($received < $color['buy'])
                                <p class="font-semibold text-warning">{{ __(':amount short of the plan', ['amount' => $format($color['buy'] - $received)]) }}</p>
                            @else
                                <p class="font-semibold text-success">{{ __('All fabric is in') }}</p>
                            @endif
                            @if ($difference > 0)
                                <p class="font-semibold text-error">{{ __('Used :amount more than planned', ['amount' => $format($difference)]) }}</p>
                            @elseif ($difference < 0)
                                <p class="text-body">{{ __('Used :amount less than planned', ['amount' => $format(-$difference)]) }}</p>
                            @endif
                            @if ($received !== null && $used !== null)
                                @if ($used > $received)
                                    <p class="font-semibold text-error">{{ __('Used is more than received') }}</p>
                                @else
                                    <p class="text-body">{{ __('Left over :amount', ['amount' => $format($received - $used)]) }}</p>
                                @endif
                            @endif
                        </div>
                    </div>
                @endforeach
                @can('manufacturing.production.manage')
                    <x-ui.button type="submit" size="sm">{{ __('Save fabric') }}</x-ui.button>
                @endcan
            </fieldset>
        </form>
    @endif
</section>
