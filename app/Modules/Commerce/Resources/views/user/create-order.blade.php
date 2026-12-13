@php
    $editingOrder ??= null;
    $sourceOrder = $editingOrder ?? $completingOrder;
    $editCustomer = $editingOrder ? ($editingOrder->customer_snapshot ?? []) : [];
    $draftKey = $editingOrder ? 'order-edit:v2:'.$workspaceId.':'.$editingOrder->id.':'.$editingOrder->updated_at?->timestamp : 'order-draft:'.$workspaceId.':'.($completingOrder?->id ?? 'new');
@endphp
<x-layouts.user :title="$editingOrder ? __('Edit order :number', ['number' => $editingOrder->number]) : __('Create Order')">
    <div class="space-y-6" x-data="orderBuilder()" data-products="{{ json_encode($products) }}" data-old-groups="{{ json_encode(old('_token') ? old('groups', []) : ($orderGroups ?? [])) }}" data-old-boxes="{{ json_encode(old('_token') ? old('boxes', []) : ($orderBoxes ?? [])) }}" data-box-templates="{{ json_encode($boxTemplates ?? []) }}" data-has-old="{{ old('_token') ? '1' : '0' }}" data-currency="{{ $settings->currency }}" data-draft-key="{{ $draftKey }}" data-shipping-method="{{ old('shipping_method_id', $editingOrder?->shipping_method_id) }}" data-same-as-customer="{{ $editingOrder ? '0' : '1' }}" data-original-total="{{ $editingOrder?->total }}">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                @if ($editingOrder)
                    <a href="{{ route('user.commerce.orders.show', $editingOrder) }}" class="inline-flex items-center gap-1 text-sm text-body hover:text-title"><i class="ph ph-arrow-left"></i> {{ $editingOrder->number }}</a>
                @endif
                <h1 class="heading-3">{{ $editingOrder ? __('Edit order :number', ['number' => $editingOrder->number]) : __('Create Order') }}</h1>
                <p class="text-body">{{ $settings->currency }} · {{ ! ($retailEnabled ?? true) ? __('Owner-configured wholesale boxes') : (($wholesaleEnabled ?? true) ? __('Retail pieces and owner-configured wholesale boxes') : __('Retail pieces')) }}</p>
            </div>
            <p class="text-sm text-body" x-show="savedAt" x-cloak x-text="`{{ __('Progress saved') }} ${savedAt}`"></p>
        </header>

        <div x-show="restoredAt" x-cloak class="section-card flex flex-wrap items-center justify-between gap-3 border-l-4 border-primary" data-draft-restored>
            <p class="text-sm font-medium" x-text="`{{ __('Restored your unfinished order from') }} ${restoredAt}`"></p>
            <button type="button" class="btn-sm btn-outline" @click="clearForm()" data-draft-clear>{{ __('Clear form') }}</button>
        </div>

        @if ($editingOrder)
            <div class="order-edit-notice" data-order-edit-notice>
                <i class="ph ph-info shrink-0 text-base text-primary" aria-hidden="true"></i>
                <p>{{ __('Change the products in this order') }} · {{ __('Customer, delivery address and shipping method stay as they are.') }} {{ __('Prices are recalculated with today\'s prices and the stock held for this order follows the new quantities.') }}@if ($editingOrder->boxes()->exists()) {{ __('Packing progress is reset and the boxes are rebuilt.') }}@endif
                    @if ($editingOrder->payment_state === 'paid' || $editingOrder->inventory_adjusted_at)<strong class="text-title">{{ __('This order is already paid. If the total changes, collect or refund the difference with the customer.') }}</strong>@endif
                    @if (! empty($unavailableLines))<strong class="text-danger" data-unavailable-lines>{{ __('No longer available and will be removed:') }} {{ implode(', ', $unavailableLines) }}</strong>@endif
                </p>
            </div>
        @endif

        @if ($errors->any())
            <div class="section-card border-l-4 border-danger" role="alert">
                <p class="font-semibold text-danger">{{ __('Please fix the following:') }}</p>
                <ul class="mt-2 list-disc ps-5 text-sm text-danger">
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form id="manualOrderForm" method="POST" action="{{ $editingOrder ? route('user.commerce.orders.update', $editingOrder) : ($completingOrder ? route('user.commerce.orders.complete', $completingOrder) : route('user.commerce.orders.store')) }}" class="grid gap-6 lg:grid-cols-3" @input.debounce.500ms="saveDraft()" @change="saveDraft()" @submit="submitting($event)">
            @csrf
            @if ($editingOrder)
                @method('PUT')
            @endif
            <input type="hidden" name="submission_reference" value="{{ old('submission_reference', (string) \Illuminate\Support\Str::uuid()) }}">

            <div class="space-y-6 lg:col-span-2">
                @if ($editingOrder)
                    @if ($editingOrder->contact_id)<input type="hidden" name="contact_id" value="{{ $editingOrder->contact_id }}">@endif
                    @foreach (['name', 'phone', 'email'] as $field)
                        <input type="hidden" name="customer[{{ $field }}]" value="{{ $editCustomer[$field] ?? '' }}">
                    @endforeach
                    @foreach (['name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'] as $field)
                        <input type="hidden" name="shipping_address[{{ $field }}]" value="{{ $editingOrder->shipping_address[$field] ?? '' }}">
                    @endforeach
                    <input type="hidden" name="shipping_method_id" value="{{ $editingOrder->shipping_method_id }}">
                @else
                <section class="section-card space-y-4">
                    <h2 class="heading-5">{{ __('1. Customer') }}</h2>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label for="contact_id" class="form-label">{{ __('Existing contact (optional)') }}</label>
                            <select id="contact_id" name="contact_id" @change="selectContact($event)" class="form-input">
                                <option value="">{{ __('New customer') }}</option>
                                @foreach ($contacts as $contact)
                                    <option value="{{ $contact->id }}" data-name="{{ $contact->name }}" data-phone="{{ $contact->phone }}" data-email="{{ $contact->email }}" data-country="{{ $contact->country }}" data-city="{{ $contact->city }}" @selected(old('contact_id', $sourceOrder?->contact_id) == $contact->id)>{{ $contact->name }} · {{ $contact->phone }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div><label for="customer_name" class="form-label">{{ __('Customer name') }}</label><input id="customer_name" name="customer[name]" class="form-input" maxlength="150" value="{{ old('customer.name', $editCustomer['name'] ?? '') }}" @input="mirror('name')"></div>
                        <div><label for="customer_phone" class="form-label">{{ __('Customer phone') }}</label><input id="customer_phone" name="customer[phone]" class="form-input" maxlength="30" value="{{ old('customer.phone', $editCustomer['phone'] ?? '') }}" @input="mirror('phone')"></div>
                        <div class="md:col-span-2"><label for="customer_email" class="form-label">{{ __('Customer email') }}</label><input id="customer_email" name="customer[email]" type="email" class="form-input" value="{{ old('customer.email', $editCustomer['email'] ?? '') }}"></div>
                    </div>
                </section>

                <section class="section-card space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="heading-5">{{ __('2. Delivery address') }}</h2>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" x-model="sameAsCustomer" @change="mirror('name'); mirror('phone')"> {{ __('Recipient same as customer') }}</label>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        @foreach (['name' => 'Recipient name', 'phone' => 'Delivery phone', 'line1' => 'Address', 'line2' => 'Address line 2', 'city' => 'City', 'state' => 'State / region', 'postal_code' => 'Postal code', 'country' => 'Country code'] as $field => $label)
                            <div><label for="shipping_{{ $field }}" class="form-label">{{ __($label) }}</label><input id="shipping_{{ $field }}" name="shipping_address[{{ $field }}]" class="form-input @if ($field === 'country') uppercase @endif" value="{{ old('shipping_address.'.$field, $sourceOrder?->shipping_address[$field] ?? '') }}" @if (in_array($field, ['name', 'phone', 'line1', 'city', 'country'])) required @endif @if ($field === 'country') maxlength="2" placeholder="US" @input="$el.value = $el.value.toUpperCase()" @endif></div>
                        @endforeach
                    </div>
                </section>
                @endif

                @if ($editingOrder)
                <section class="section-card space-y-3">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="heading-5">{{ __('Products') }}</h2>
                        <p class="text-xs text-body" x-text="`${totalBoxes()} {{ __('boxes') }} · ${groups.length} {{ __('lines') }} · ${totalPieces()} {{ __('pcs') }}`" data-products-summary></p>
                    </div>
                    <template x-for="(box, boxIndex) in boxes" :key="box.key">
                        <div class="order-box" :class="{ 'order-box-error': boxError(box) }" data-order-box>
                            <template x-if="boxTemplate(box)"><input type="hidden" :name="`boxes[${boxIndex}][template_id]`" :value="boxTemplate(box).id"></template>
                            <input type="hidden" :name="`boxes[${boxIndex}][pack_count]`" :value="box.pack_count">
                            <template x-for="(item, itemIndex) in boxItems(box)" :key="item.variant_id">
                                <div class="hidden">
                                    <input type="hidden" :name="`boxes[${boxIndex}][items][${itemIndex}][variant_id]`" :value="item.variant_id">
                                    <input type="hidden" :name="`boxes[${boxIndex}][items][${itemIndex}][quantity]`" :value="item.quantity">
                                </div>
                            </template>
                            <div class="order-box-head">
                                <span class="order-box-icon" aria-hidden="true"><i class="ph ph-package"></i></span>
                                <div class="min-w-0 flex-1 space-y-1">
                                    <div class="flex flex-wrap items-baseline gap-x-2">
                                        <p class="text-sm font-semibold text-title" x-text="boxTitle(box)" data-box-title></p>
                                        <span class="order-edit-meta" x-text="`${boxPieces(box)} {{ __('pcs') }} · ${boxWeight(box).toFixed(2)} / ${boxMax(box)} kg`" data-box-weight></span>
                                        <span class="ms-auto text-sm font-semibold text-title" x-show="boxTotal(boxIndex) !== null" x-text="`${currency} ${boxTotal(boxIndex)}`"></span>
                                    </div>
                                    <meter class="order-box-meter" min="0" :max="boxMax(box) || 1" :low="(boxMax(box) || 1) * 0.9" :high="boxMax(box) || 1" :optimum="0" :value="Math.min(boxWeight(box), boxMax(box) || boxWeight(box))" :aria-label="'{{ __('Box weight') }}'"></meter>
                                </div>
                                <select class="order-edit-select" x-model="box.template_id" @change="afterRowChange()" aria-label="{{ __('Box size') }}" data-box-size>
                                    <option value="">{{ __('Auto · smallest that fits') }}</option>
                                    <template x-for="template in templates" :key="template.id"><option :value="String(template.id)" :selected="String(template.id) === String(box.template_id)" x-text="`${template.name} · {{ __('up to') }} ${template.max_weight_kg} kg`"></option></template>
                                </select>
                                <button type="button" class="order-edit-icon-btn text-danger" x-show="groups.length + boxes.length > 1" @click="removeBox(box)" aria-label="{{ __('Remove box') }}" title="{{ __('Remove box') }}"><i class="ph ph-trash"></i></button>
                            </div>
                            <p class="order-box-note" :class="{ 'order-box-note-error': boxError(box) }" x-show="boxNote(box)" x-cloak x-text="boxNote(box)" data-box-note></p>
                            <div class="order-box-rows">
                                <template x-for="row in box.rows" :key="row.key">
                                    <div class="order-box-row" :class="{ 'order-edit-line-short': rowShort(row).length }" data-box-row>
                                        <div class="order-edit-top">
                                            <template x-if="productById(row.product_id).image_url"><img class="order-edit-thumb" :src="productById(row.product_id).image_url" alt="" loading="lazy"></template>
                                            <span class="order-edit-swatch" x-show="rowColor(row)" :style="swatchStyle(rowColor(row))" aria-hidden="true"></span>
                                            <p class="min-w-0 flex-1 truncate text-sm font-medium text-title" x-text="rowLabel(row)"></p>
                                            <span class="order-edit-meta" x-text="`${rowPieces(row)} {{ __('pcs') }}`"></span>
                                            <button type="button" class="order-edit-icon-btn text-danger" @click="removeBoxRow(box, row)" aria-label="{{ __('Remove from box') }}" title="{{ __('Remove from box') }}"><i class="ph ph-x"></i></button>
                                        </div>
                                        <div class="order-box-sizes" role="group" aria-label="{{ __('Pieces per size') }}">
                                            <template x-for="variant in rowSizes(row)" :key="variant.id">
                                                <div class="order-box-size" :class="{ 'order-box-size-on': Number(row.qty[variant.id] || 0) > 0, 'order-box-size-out': variant.stock < 1 }" :title="variant.stock < 1 ? `${variant.size} · {{ __('Sold out') }}` : `${variant.size} · ${variant.stock} {{ __('in stock') }}`">
                                                    <span class="order-box-size-label" x-text="variant.size"></span>
                                                    <button type="button" @click="stepSize(row, variant, -1)" :aria-label="`{{ __('Fewer') }} ${variant.size}`"><i class="ph ph-minus"></i></button>
                                                    <input type="number" min="0" max="10000" inputmode="numeric" :value="Number(row.qty[variant.id] || 0)" @input.debounce.300ms="setSize(row, variant, $event.target.value)" :aria-label="`${variant.size} {{ __('pieces') }}`">
                                                    <button type="button" @click="stepSize(row, variant, 1)" :aria-label="`{{ __('More') }} ${variant.size}`"><i class="ph ph-plus"></i></button>
                                                </div>
                                            </template>
                                        </div>
                                        <p class="order-edit-stock-alert" role="alert" x-show="rowShort(row).length" x-cloak>
                                            <i class="ph ph-warning-circle" aria-hidden="true"></i>
                                            <span x-text="`{{ __('Not enough stock:') }} ${rowShort(row).map(stock => `${stock.size} (${stock.available} {{ __('left') }}, {{ __('need') }} ${stock.required})`).join(' · ')}`"></span>
                                        </p>
                                    </div>
                                </template>
                            </div>
                            <div class="order-box-picker" x-show="box.picker" x-cloak data-box-picker>
                                <select class="order-edit-select min-w-0 flex-1" x-model="box.pickerProduct" aria-label="{{ __('Product to add') }}">
                                    <option value="">{{ __('Choose a product') }}</option>
                                    <template x-for="product in retailProducts()" :key="product.id"><option :value="String(product.id)" x-text="product.name"></option></template>
                                </select>
                                <div class="flex flex-wrap items-center gap-1.5" x-show="box.pickerProduct && (productById(box.pickerProduct).colors || []).length">
                                    <span class="order-edit-meta">{{ __('Colour:') }}</span>
                                    <template x-for="color in productById(box.pickerProduct).colors || []" :key="color.id">
                                        <button type="button" class="order-edit-swatch" :class="{ 'order-chip-disabled': color.stock < 1 }" :style="swatchStyle(color)" :title="color.stock < 1 ? `${color.name} · {{ __('Sold out') }}` : color.name" :aria-label="color.name" @click="addBoxRow(box, box.pickerProduct, color.id)"></button>
                                    </template>
                                </div>
                                <button type="button" class="btn btn-primary btn-sm" x-show="box.pickerProduct && ! (productById(box.pickerProduct).colors || []).length" @click="addBoxRow(box, box.pickerProduct, null)">{{ __('Add') }}</button>
                                <button type="button" class="btn btn-outline btn-sm" @click="box.picker = false; box.pickerProduct = ''">{{ __('Cancel') }}</button>
                            </div>
                            <button type="button" class="order-box-add" x-show="! box.picker" @click="box.picker = true" data-box-add-product><i class="ph ph-plus"></i> {{ __('Add product to box') }}</button>
                        </div>
                    </template>
                    <div class="order-edit-list" x-show="groups.length">
                        <template x-for="(group, index) in groups" :key="group.key">
                            <div class="order-edit-line" :class="{ 'order-edit-line-short': lineShort(group).length }">
                                <template x-if="group.locked">
                                    <div class="order-edit-top" data-locked-group>
                                        <input type="hidden" :name="`groups[${index}][keep_group_id]`" :value="group.keep_group_id">
                                        <input type="hidden" :name="`groups[${index}][product_id]`" :value="group.product_id">
                                        <input type="hidden" :name="`groups[${index}][mode]`" :value="group.mode">
                                        <input type="hidden" :name="`groups[${index}][color_id]`" :value="group.color_id">
                                        <input type="hidden" :name="`groups[${index}][box_count]`" :value="group.box_count">
                                        <i class="ph ph-lock-simple text-body" aria-hidden="true"></i>
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm font-medium text-title" x-text="group.label"></p>
                                            <p class="order-edit-meta" x-text="group.contents ? `${group.contents} · {{ __('customer-built pack, kept as ordered') }}` : '{{ __('Customer-built pack · kept as ordered') }}'"></p>
                                        </div>
                                        <span class="text-sm font-semibold text-title" x-show="lineTotal(index) !== null" x-text="`${currency} ${lineTotal(index)}`"></span>
                                        <button type="button" class="order-edit-icon-btn text-danger" @click="remove(group)" x-show="groups.length + boxes.length > 1" aria-label="{{ __('Remove') }}" title="{{ __('Remove') }}"><i class="ph ph-trash"></i></button>
                                    </div>
                                </template>
                                <template x-if="! group.locked">
                                    <div class="space-y-2">
                                        <div class="order-edit-top">
                                            <template x-if="product(group).image_url"><img class="order-edit-thumb" :src="product(group).image_url" alt="" loading="lazy"></template>
                                            <select class="order-edit-select min-w-0 flex-1" :name="`groups[${index}][product_id]`" x-model="group.product_id" @change="reset(group); afterRowChange()" required aria-label="{{ __('Product') }}">
                                                <option value="">{{ __('Select product') }}</option>
                                                <template x-for="product in products" :key="product.id"><option :value="product.id" x-text="product.name" :selected="Number(product.id) === Number(group.product_id)"></option></template>
                                            </select>
                                            <input type="hidden" :name="`groups[${index}][mode]`" :value="group.mode">
                                            @if (($retailEnabled ?? true) && ($wholesaleEnabled ?? true))
                                                <div class="order-edit-toggle" role="group" aria-label="{{ __('Purchase type') }}">
                                                    <button type="button" :class="{ 'order-edit-toggle-active': group.mode === 'retail' }" :aria-pressed="group.mode === 'retail'" @click="setMode(group, 'retail')">{{ __('Retail') }}</button>
                                                    <button type="button" :class="{ 'order-edit-toggle-active': group.mode === 'wholesale' }" :aria-pressed="group.mode === 'wholesale'" @click="setMode(group, 'wholesale')">{{ __('Boxes') }}</button>
                                                </div>
                                            @endif
                                            <div class="order-edit-stepper">
                                                <button type="button" @click="step(group, -1)" aria-label="{{ __('Decrease') }}"><i class="ph ph-minus"></i></button>
                                                <input type="number" min="1" :max="group.mode === 'retail' ? 10000 : 100" :name="`groups[${index}][${group.mode === 'retail' ? 'quantity' : 'box_count'}]`" x-model.number="group.count" @input.debounce.400ms="schedulePreview()" required :aria-label="group.mode === 'retail' ? '{{ __('Pieces') }}' : '{{ __('Boxes') }}'">
                                                <button type="button" @click="step(group, 1)" aria-label="{{ __('Increase') }}"><i class="ph ph-plus"></i></button>
                                            </div>
                                            <span class="order-edit-meta w-10" x-text="group.mode === 'retail' ? '{{ __('pcs') }}' : '{{ __('boxes') }}'"></span>
                                            <button type="button" class="order-edit-icon-btn" @click="duplicate(group)" aria-label="{{ __('Duplicate') }}" title="{{ __('Duplicate') }}"><i class="ph ph-copy"></i></button>
                                            <button type="button" class="order-edit-icon-btn text-danger" x-show="groups.length + boxes.length > 1" @click="remove(group)" aria-label="{{ __('Remove') }}" title="{{ __('Remove') }}"><i class="ph ph-trash"></i></button>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                                            <template x-if="group.mode === 'retail'"><input type="hidden" :name="`groups[${index}][variant_id]`" :value="group.variant_id"></template>
                                            <template x-if="group.mode === 'wholesale'"><input type="hidden" :name="`groups[${index}][color_id]`" :value="group.color_id"></template>
                                            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('Colour') }}" x-show="(product(group).colors || []).length">
                                                <template x-for="color in visibleColors(group)" :key="color.id">
                                                    <button type="button" class="order-edit-swatch" :class="{ 'order-edit-swatch-active': Number(color.id) === Number(group.color_id), 'order-chip-disabled': color.stock < 1 }" :style="swatchStyle(color)" :disabled="color.stock < 1" :title="color.stock < 1 ? `${color.name} · {{ __('Sold out') }}` : color.name" :aria-label="color.name" :aria-pressed="Number(color.id) === Number(group.color_id)" @click="pickColor(group, color)"></button>
                                                </template>
                                                <button type="button" class="order-edit-more" x-show="hiddenColorCount(group) > 0 || group.showAllColors" @click="group.showAllColors = ! group.showAllColors" x-text="group.showAllColors ? '{{ __('Less') }}' : `+${hiddenColorCount(group)}`" :aria-expanded="Boolean(group.showAllColors)"></button>
                                                <span class="text-xs font-semibold text-title" x-text="colorName(group)"></span>
                                            </div>
                                            <template x-if="group.mode === 'retail'">
                                                <div class="flex flex-wrap items-center gap-1" role="group" aria-label="{{ __('Size') }}" x-init="syncRetailColor(group)" x-show="! (product(group).colors || []).length || group.color_id">
                                                    <template x-for="variant in retailSizes(group)" :key="variant.id">
                                                        <button type="button" class="order-edit-size" :class="{ 'order-edit-size-active': Number(variant.id) === Number(group.variant_id), 'order-chip-disabled': variant.stock < 1 }" :disabled="variant.stock < 1" :title="variant.stock < 1 ? '{{ __('Sold out') }}' : variant.size" :aria-pressed="Number(variant.id) === Number(group.variant_id)" @click="pickSize(group, variant)" x-text="variant.size"></button>
                                                    </template>
                                                </div>
                                            </template>
                                            <span class="order-edit-meta" x-show="group.mode === 'wholesale' && group.color_id" x-text="ratioShort(group)"></span>
                                            <span class="ms-auto text-sm font-semibold text-title" x-show="lineTotal(index) !== null" x-text="`${currency} ${lineTotal(index)}`" data-line-total></span>
                                        </div>
                                        <p class="order-edit-stock-alert" role="alert" x-show="lineShort(group).length" x-cloak data-line-short-stock>
                                            <i class="ph ph-warning-circle" aria-hidden="true"></i>
                                            <span x-text="`{{ __('Not enough stock:') }} ${lineShort(group).map(stock => `${stock.size} (${stock.available} {{ __('left') }}, {{ __('need') }} ${stock.required})`).join(' · ')}`"></span>
                                        </p>
                                        <p class="order-edit-merge" x-show="duplicateOf(group, index) !== null" x-cloak data-merge-hint>
                                            <span x-text="`{{ __('Same product and colour as line') }} ${duplicateOf(group, index) + 1}.`"></span>
                                            <button type="button" class="font-semibold text-primary hover:underline" @click="merge(group, index)">{{ __('Merge lines') }}</button>
                                        </p>
                                        <p class="text-xs text-error" x-show="showMissing && ! isComplete(group)" x-cloak x-text="group.mode === 'retail' ? '{{ __('Choose a colour and size.') }}' : '{{ __('Choose a colour.') }}'"></p>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline btn-sm" @click="add(); afterRowChange()"><i class="ph ph-plus"></i> {{ __('Add line') }}</button>
                        <button type="button" class="btn btn-outline btn-sm" x-show="! boxes.length && templates.length" x-cloak @click="addBox()" data-add-box><i class="ph ph-package"></i> {{ __('Add custom box') }}</button>
                    </div>
                </section>
                @else
                <section class="section-card space-y-4">
                    <h2 class="heading-5">{{ __('3. Products') }}</h2>
                    <template x-for="(group, index) in groups" :key="group.key">
                        <div class="space-y-3 rounded-md border border-border p-4">
                            <template x-if="group.locked">
                                <div class="flex flex-wrap items-center justify-between gap-2" data-locked-group>
                                    <input type="hidden" :name="`groups[${index}][keep_group_id]`" :value="group.keep_group_id">
                                    <input type="hidden" :name="`groups[${index}][product_id]`" :value="group.product_id">
                                    <input type="hidden" :name="`groups[${index}][mode]`" value="wholesale">
                                    <input type="hidden" :name="`groups[${index}][color_id]`" :value="group.color_id">
                                    <input type="hidden" :name="`groups[${index}][box_count]`" :value="group.box_count">
                                    <div>
                                        <p class="font-medium text-title" x-text="group.label"></p>
                                        <p class="text-xs text-body">{{ __('Customer-built pack · kept as ordered') }}</p>
                                    </div>
                                    <i class="ph ph-lock-simple text-body" aria-hidden="true"></i>
                                </div>
                            </template>
                            <template x-if="! group.locked">
                            <div class="grid gap-3 md:grid-cols-4">
                                <div class="md:col-span-2">
                                    <label class="form-label">{{ __('Product') }}</label>
                                    <select class="form-input" :name="`groups[${index}][product_id]`" x-model="group.product_id" @change="reset(group)" required>
                                        <option value="">{{ __('Select product') }}</option>
                                        <template x-for="product in products" :key="product.id"><option :value="product.id" x-text="product.price ? `${product.name} — from ${currency} ${product.price}` : product.name" :selected="Number(product.id) === Number(group.product_id)"></option></template>
                                    </select>
                                </div>
                                <div>
                                    <label class="form-label">{{ __('Purchase type') }}</label>
                                    <select class="form-input" :name="`groups[${index}][mode]`" x-model="group.mode" @change="schedulePreview()">
                                        @if ($retailEnabled ?? true)<option value="retail">{{ __('Retail pieces') }}</option>@endif
                                        @if ($wholesaleEnabled ?? true)<option value="wholesale">{{ __('Wholesale boxes') }}</option>@endif
                                    </select>
                                </div>
                                <div>
                                    <label class="form-label" x-text="group.mode === 'retail' ? '{{ __('Pieces') }}' : '{{ __('Boxes') }}'"></label>
                                    <div class="flex items-stretch">
                                        <button type="button" class="btn btn-outline px-3" @click="step(group, -1)" aria-label="{{ __('Decrease') }}">−</button>
                                        <input class="form-input mx-1 text-center" type="number" min="1" :max="group.mode === 'retail' ? 10000 : 100" :name="`groups[${index}][${group.mode === 'retail' ? 'quantity' : 'box_count'}]`" x-model.number="group.count" @input.debounce.400ms="schedulePreview()" required>
                                        <button type="button" class="btn btn-outline px-3" @click="step(group, 1)" aria-label="{{ __('Increase') }}">+</button>
                                    </div>
                                </div>
                                <template x-if="group.mode === 'retail'">
                                    <div class="space-y-3 md:col-span-4" x-init="syncRetailColor(group)">
                                        <input type="hidden" :name="`groups[${index}][variant_id]`" :value="group.variant_id">
                                        <div x-show="(product(group).colors || []).length">
                                            <p class="form-label">{{ __('Colour') }}</p>
                                            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Colour') }}">
                                                <template x-for="color in product(group).colors || []" :key="color.id">
                                                    <button type="button" class="order-chip" :class="{ 'order-chip-active': Number(color.id) === Number(group.color_id), 'order-chip-disabled': color.stock < 1 }" :disabled="color.stock < 1" :title="color.stock < 1 ? '{{ __('Sold out') }}' : color.name" :aria-pressed="Number(color.id) === Number(group.color_id)" @click="pickColor(group, color)">
                                                        <span class="order-chip-swatch" :style="swatchStyle(color)"></span>
                                                        <span x-text="color.name"></span>
                                                        <i class="ph-bold ph-check text-xs text-primary" x-show="Number(color.id) === Number(group.color_id)"></i>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                        <div>
                                            <p class="form-label">{{ __('Size') }}</p>
                                            <p class="text-xs text-body" x-show="(product(group).colors || []).length && ! group.color_id">{{ __('Choose a colour first') }}</p>
                                            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Size') }}" x-show="! (product(group).colors || []).length || group.color_id">
                                                <template x-for="variant in retailSizes(group)" :key="variant.id">
                                                    <button type="button" class="order-size-chip" :class="{ 'order-chip-active': Number(variant.id) === Number(group.variant_id), 'order-chip-disabled': variant.stock < 1 }" :disabled="variant.stock < 1" :title="variant.stock < 1 ? '{{ __('Sold out') }}' : variant.size" :aria-pressed="Number(variant.id) === Number(group.variant_id)" @click="pickSize(group, variant)" x-text="variant.size"></button>
                                                </template>
                                            </div>
                                        </div>
                                        <p class="text-xs text-error" x-show="showMissing && ! group.variant_id" x-cloak>{{ __('Choose a colour and size.') }}</p>
                                    </div>
                                </template>
                                <template x-if="group.mode === 'wholesale'">
                                    <div class="space-y-2 md:col-span-4">
                                        <input type="hidden" :name="`groups[${index}][color_id]`" :value="group.color_id">
                                        <p class="form-label">{{ __('Colour') }}</p>
                                        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Colour') }}">
                                            <template x-for="color in product(group).colors || []" :key="color.id">
                                                <button type="button" class="order-chip" :class="{ 'order-chip-active': Number(color.id) === Number(group.color_id), 'order-chip-disabled': color.stock < 1 }" :disabled="color.stock < 1" :title="color.stock < 1 ? '{{ __('Sold out') }}' : color.name" :aria-pressed="Number(color.id) === Number(group.color_id)" @click="group.color_id = String(color.id); afterRowChange()">
                                                    <span class="order-chip-swatch" :style="swatchStyle(color)"></span>
                                                    <span x-text="color.name"></span>
                                                    <i class="ph-bold ph-check text-xs text-primary" x-show="Number(color.id) === Number(group.color_id)"></i>
                                                </button>
                                            </template>
                                        </div>
                                        <p class="text-xs text-error" x-show="showMissing && ! group.color_id" x-cloak>{{ __('Choose a colour.') }}</p>
                                    </div>
                                </template>
                            </div>
                            </template>
                            <p class="text-sm text-body" x-show="group.mode === 'wholesale' && group.color_id && ! group.locked" x-text="ratio(group)"></p>
                            <div class="flex gap-4 text-sm">
                                <button type="button" class="text-primary" x-show="! group.locked" @click="duplicate(group)">{{ __('Duplicate') }}</button>
                                <button type="button" class="text-danger" x-show="groups.length > 1" @click="remove(group)">{{ __('Remove') }}</button>
                            </div>
                        </div>
                    </template>
                    <button type="button" class="btn btn-outline" @click="add()">+ {{ __('Add product') }}</button>
                </section>
                @endif
            </div>

            <aside class="lg:col-span-1">
                <section class="section-card space-y-3 lg:sticky lg:top-4">
                    <div class="flex items-center justify-between">
                        <h2 class="heading-5">{{ $editingOrder ? __('Summary') : __('4. Summary') }}</h2>
                        <button type="button" class="text-sm text-primary" @click="preview()" :disabled="busy" x-text="busy ? '{{ __('Updating…') }}' : '{{ __('Refresh') }}'"></button>
                    </div>
                    <p class="text-danger" role="alert" x-show="error" x-text="error"></p>
                    <p class="text-sm text-body" x-show="!quote && !error">{{ __('Pick products to see the total.') }}</p>
                    <template x-if="quote">
                        <div class="space-y-3">
                            <div class="flex justify-between"><span>{{ __('Merchandise') }}</span><span class="font-semibold" x-text="`${quote.currency} ${quote.subtotal}`"></span></div>
                            @if ($editingOrder)
                                <div class="flex justify-between text-sm"><span>{{ __('Shipping') }}</span><span x-text="quote.shipping_required ? (quote.shipping_amount !== null ? `${quote.currency} ${quote.shipping_amount}` : '{{ __('Quote required') }}') : '{{ __('Included') }}'"></span></div>
                            @else
                            <div>
                                <label class="form-label">{{ __('Shipping') }}</label>
                                <select class="form-input" name="shipping_method_id" x-model="shippingMethodId">
                                    <option value="">{{ __('Best available shipping / request quote') }}</option>
                                    <template x-for="option in quote.shipping_options" :key="option.id"><option :value="option.id" :selected="String(option.id) === String(shippingMethodId)" x-text="`${option.name}: ${option.currency} ${option.price}`"></option></template>
                                </select>
                            </div>
                            @endif
                            <div class="flex justify-between border-t border-border pt-3 text-lg font-bold">
                                <span>{{ __('Total') }}</span>
                                <span x-text="quote.shipping_quote_required ? '{{ __('Shipping quote required') }}' : `${quote.currency} ${quote.total}`"></span>
                            </div>
                            @if ($editingOrder)
                                <div class="flex justify-between text-sm text-body" x-show="totalChange() !== null" x-cloak data-total-change>
                                    <span>{{ __('Change from original') }}</span>
                                    <span class="font-semibold" :class="totalChange() > 0 ? 'text-danger' : (totalChange() < 0 ? 'text-success' : 'text-body')" x-text="`${totalChange() > 0 ? '+' : (totalChange() < 0 ? '−' : '')}${quote.currency} ${Math.abs(totalChange()).toFixed(2)}`"></span>
                                </div>
                            @endif
                            <p class="order-edit-stock-alert" role="alert" x-show="shortStock().length" x-cloak data-short-stock x-text="`{{ __('Not enough stock') }}: ${shortLineCount()} {{ __('line(s) highlighted') }} · ${shortStock().length} {{ __('size(s) short') }}`"></p>
                        </div>
                    </template>
                    <div class="flex flex-col gap-2 pt-2">
                        @if ($editingOrder)
                            <button type="submit" value="0" class="btn btn-primary" :disabled="!hasProduct() || busy || ! boxesReady()" data-save-order-changes>{{ __('Save changes') }}</button>
                            <a href="{{ route('user.commerce.orders.show', $editingOrder) }}" class="btn btn-outline">{{ __('Cancel') }}</a>
                        @else
                            <button type="submit" name="draft" value="0" class="btn btn-primary" :disabled="!hasProduct()">{{ __('Create order and reserve stock') }}</button>
                        @endif
                        @unless ($completingOrder || $editingOrder)
                            <button type="submit" name="draft" value="1" class="btn btn-outline" :disabled="!hasProduct()">{{ __('Save draft') }}</button>
                        @endunless
                    </div>
                </section>
            </aside>
        </form>
        @if ($editingOrder && ($canManagePayments ?? false))
            <div class="grid gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    @include('commerce::user.partials.order.payment-proof-form', ['order' => $editingOrder])
                </div>
            </div>
        @endif
    </div>
    @push('scripts')
    <script>
        function orderBuilder() {
            'use strict';
            const draftMaxAgeMs = 7 * 24 * 60 * 60 * 1000;
            return {
                products: [], groups: [], boxes: [], templates: [], quote: null, error: '', busy: false, currency: '', showMissing: false,
                sameAsCustomer: true, shippingMethodId: '', draftKey: '', restoredAt: '', restoring: false, savedAt: '', previewTimer: null,
                init() {
                    this.draftKey = this.$el.dataset.draftKey;
                    this.currency = this.$el.dataset.currency;
                    this.products = JSON.parse(this.$el.dataset.products);
                    this.shippingMethodId = this.$el.dataset.shippingMethod || '';
                    this.sameAsCustomer = this.$el.dataset.sameAsCustomer !== '0';
                    this.groups = JSON.parse(this.$el.dataset.oldGroups).map(group => ({ ...group, count: Number(group.quantity || group.box_count || 1), key: crypto.randomUUID() }));
                    this.templates = JSON.parse(this.$el.dataset.boxTemplates || '[]');
                    this.boxes = this.readBoxes(JSON.parse(this.$el.dataset.oldBoxes || '[]'));
                    if (!this.groups.length && !this.boxes.length) { this.add(); }
                    const draft = this.readDraft();
                    if (draft && this.$el.dataset.hasOld !== '1') { this.restoreDraft(draft); } else if (this.hasProduct()) { this.schedulePreview(); }
                    window.addEventListener('pagehide', () => { 'use strict'; this.saveDraft(); });
                    document.addEventListener('visibilitychange', () => { 'use strict'; if (document.visibilityState === 'hidden') { this.saveDraft(); } });
                    setTimeout(() => { 'use strict'; this.saveDraft(); }, 1500);
                },
                form() { return document.getElementById('manualOrderForm'); },
                field(id) { return document.getElementById(id); },
                selectContact(event) {
                    const contact = event.target.selectedOptions[0];
                    const fill = (id, value) => { const input = this.field(id); if (input && !input.value && value) { input.value = value; } };
                    fill('customer_name', contact.dataset.name);
                    fill('customer_phone', contact.dataset.phone);
                    fill('customer_email', contact.dataset.email);
                    fill('shipping_name', contact.dataset.name);
                    fill('shipping_phone', contact.dataset.phone);
                    fill('shipping_city', contact.dataset.city);
                    fill('shipping_country', (contact.dataset.country || '').toUpperCase().slice(0, 2));
                    this.saveDraft();
                },
                mirror(field) { if (this.sameAsCustomer) { this.field(`shipping_${field}`).value = this.field(`customer_${field}`).value; } },
                add() { this.groups.push({ key: crypto.randomUUID(), product_id: '', mode: '{{ ($retailEnabled ?? true) ? 'retail' : 'wholesale' }}', variant_id: '', color_id: '', count: 1 }); },
                visibleColors(group) {
                    const colors = this.product(group).colors || [];
                    if (group.showAllColors || colors.length <= 8) { return colors; }
                    const visible = colors.slice(0, 8);
                    const selected = colors.find(color => Number(color.id) === Number(group.color_id));
                    return selected && !visible.includes(selected) ? [...visible.slice(0, 7), selected] : visible;
                },
                hiddenColorCount(group) { return group.showAllColors ? 0 : (this.product(group).colors || []).length - this.visibleColors(group).length; },
                lineKey(group) { return group.locked || !group.product_id ? null : `${group.product_id}:${group.mode}:${group.mode === 'retail' ? group.variant_id : group.color_id}`; },
                duplicateOf(group, index) {
                    const key = this.lineKey(group);
                    if (!key || !(group.mode === 'retail' ? group.variant_id : group.color_id)) { return null; }
                    const first = this.groups.findIndex(entry => this.lineKey(entry) === key);
                    return first >= 0 && first < index ? first : null;
                },
                merge(group, index) {
                    const target = this.groups[this.duplicateOf(group, index)];
                    if (!target) { return; }
                    const max = group.mode === 'retail' ? 10000 : 100;
                    target.count = Math.min(max, Number(target.count || 1) + Number(group.count || 1));
                    this.remove(group);
                },
                lineVariants(group) {
                    const variants = this.product(group).variants || [];
                    if (group.mode === 'retail') { return variants.filter(variant => Number(variant.id) === Number(group.variant_id)); }
                    return variants.filter(variant => Number(variant.color_id) === Number(group.color_id));
                },
                lineShort(group) {
                    if (group.locked) { return []; }
                    const variants = this.lineVariants(group);
                    return this.shortStock().map(stock => ({ ...stock, size: variants.find(variant => Number(variant.id) === Number(stock.variant_id))?.size })).filter(stock => stock.size);
                },
                shortLineCount() { return this.groups.filter(group => this.lineShort(group).length).length + this.boxes.reduce((sum, box) => sum + box.rows.filter(row => this.rowShort(row).length).length, 0); },
                totalBoxes() { return this.boxes.reduce((sum, box) => sum + Number(box.pack_count || 1), 0) + this.groups.reduce((sum, group) => sum + (group.mode === 'wholesale' ? Number(group.locked ? group.box_count : group.count) || 0 : 0), 0); },
                // Custom order boxes: retail pieces of several products packed in one box, sized by weight.
                productById(id) { return this.products.find(product => Number(product.id) === Number(id)) || {}; },
                retailProducts() { return this.products.filter(product => product.retail !== false && (product.variants || []).length); },
                findVariant(id) {
                    for (const product of this.products) {
                        const variant = (product.variants || []).find(item => Number(item.id) === Number(id));
                        if (variant) { return { product, variant }; }
                    }
                    return null;
                },
                readBoxes(list) {
                    return (list || []).map(box => {
                        const rows = [];
                        (box.items || []).forEach(item => {
                            const found = this.findVariant(item.variant_id);
                            if (!found) { return; }
                            const colorId = found.variant.color_id ? String(found.variant.color_id) : '';
                            let row = rows.find(entry => Number(entry.product_id) === Number(found.product.id) && entry.color_id === colorId);
                            if (!row) { row = { key: crypto.randomUUID(), product_id: String(found.product.id), color_id: colorId, qty: {} }; rows.push(row); }
                            row.qty[found.variant.id] = Number(row.qty[found.variant.id] || 0) + Number(item.quantity || 0);
                        });
                        return { key: box.key || crypto.randomUUID(), name: box.name || '', template_id: box.template_id ? String(box.template_id) : '', pack_count: Math.max(1, Number(box.pack_count || 1)), rows, picker: false, pickerProduct: '' };
                    });
                },
                addBox() { this.boxes.push({ key: crypto.randomUUID(), name: '', template_id: '', pack_count: 1, rows: [], picker: true, pickerProduct: '' }); },
                removeBox(box) { this.boxes = this.boxes.filter(entry => entry.key !== box.key); this.afterRowChange(); },
                addBoxRow(box, productId, colorId) {
                    const color = colorId ? String(colorId) : '';
                    if (!box.rows.some(row => Number(row.product_id) === Number(productId) && row.color_id === color)) {
                        box.rows.push({ key: crypto.randomUUID(), product_id: String(productId), color_id: color, qty: {} });
                    }
                    box.picker = false; box.pickerProduct = '';
                    this.afterRowChange();
                },
                removeBoxRow(box, row) { box.rows = box.rows.filter(entry => entry.key !== row.key); this.afterRowChange(); },
                rowSizes(row) {
                    const product = this.productById(row.product_id);
                    const variants = product.variants || [];
                    return row.color_id ? variants.filter(variant => String(variant.color_id) === row.color_id) : variants;
                },
                rowColor(row) { return (this.productById(row.product_id).colors || []).find(color => String(color.id) === row.color_id) || null; },
                rowLabel(row) { return [this.productById(row.product_id).name, this.rowColor(row)?.name].filter(Boolean).join(' · '); },
                rowPieces(row) { return Object.values(row.qty).reduce((sum, qty) => sum + Number(qty || 0), 0); },
                rowShort(row) {
                    const sizes = this.rowSizes(row);
                    return this.shortStock().map(stock => ({ ...stock, size: sizes.find(variant => Number(variant.id) === Number(stock.variant_id))?.size })).filter(stock => stock.size);
                },
                setSize(row, variant, value) { row.qty[variant.id] = Math.min(10000, Math.max(0, Math.floor(Number(value) || 0))); this.afterRowChange(); },
                stepSize(row, variant, delta) { this.setSize(row, variant, Number(row.qty[variant.id] || 0) + delta); },
                boxItems(box) {
                    return box.rows.flatMap(row => Object.entries(row.qty).filter(([, qty]) => Number(qty) > 0).map(([variantId, qty]) => ({ variant_id: Number(variantId), quantity: Number(qty) })));
                },
                boxPieces(box) { return box.rows.reduce((sum, row) => sum + this.rowPieces(row), 0); },
                boxWeight(box) {
                    return Math.round(this.boxItems(box).reduce((sum, item) => sum + (Number(this.findVariant(item.variant_id)?.variant.weight) || 0) * item.quantity, 0) * 1000) / 1000;
                },
                boxTemplate(box) {
                    const weight = this.boxWeight(box);
                    const fits = template => weight <= Number(template.max_weight_kg) + 0.0005;
                    const chosen = this.templates.find(template => String(template.id) === String(box.template_id));
                    if (chosen && fits(chosen)) { return chosen; }
                    return this.templates.find(template => fits(template)
                        && (chosen ? Number(template.max_weight_kg) >= Number(chosen.max_weight_kg) : (template.min_weight_kg === null || weight + 0.0005 >= Number(template.min_weight_kg)))) || null;
                },
                boxMax(box) { return Number((this.boxTemplate(box) || this.templates[this.templates.length - 1] || {}).max_weight_kg || 0); },
                boxTitle(box) {
                    const name = this.boxTemplate(box)?.name || box.name || '{{ __('Custom box') }}';
                    return box.pack_count > 1 ? `${name} × ${box.pack_count}` : name;
                },
                boxError(box) {
                    if (!this.boxPieces(box)) { return '{{ __('Add pieces to this box or remove it.') }}'; }
                    const template = this.boxTemplate(box);
                    const largest = this.templates[this.templates.length - 1];
                    if (!template) { return `{{ __('Too heavy for the largest box') }} (${largest ? largest.max_weight_kg : 0} kg). {{ __('Remove some pieces.') }}`; }
                    if (template.min_weight_kg !== null && this.boxWeight(box) + 0.0005 < Number(template.min_weight_kg)) { return `{{ __('Fill this box to at least') }} ${template.min_weight_kg} kg {{ __('or pick a smaller box.') }}`; }
                    return '';
                },
                boxNote(box) {
                    const error = this.boxError(box);
                    if (error) { return error; }
                    const chosen = this.templates.find(template => String(template.id) === String(box.template_id));
                    const template = this.boxTemplate(box);
                    return chosen && template && template.id !== chosen.id ? `{{ __('Moved up to') }} ${template.name}: {{ __('the pieces weigh more than') }} ${chosen.name} {{ __('holds') }} (${chosen.max_weight_kg} kg).` : '';
                },
                quoteGroupTotal(group) { return group ? (group.items || []).reduce((sum, item) => sum + Number(item.line_total || 0), 0) : null; },
                lineTotal(index) {
                    if (!this.quote?.groups) { return null; }
                    const total = this.quoteGroupTotal(this.quote.groups[index]);
                    return total === null ? null : total.toFixed(Number(this.quote.precision ?? 2));
                },
                boxTotal(boxIndex) {
                    if (!this.quote?.groups) { return null; }
                    let offset = this.groups.length;
                    for (let index = 0; index < boxIndex; index++) { offset += this.boxes[index].rows.filter(row => this.rowPieces(row) > 0).length; }
                    const count = this.boxes[boxIndex].rows.filter(row => this.rowPieces(row) > 0).length;
                    const groups = this.quote.groups.slice(offset, offset + count);
                    if (groups.length !== count) { return null; }
                    return groups.reduce((sum, group) => sum + this.quoteGroupTotal(group), 0).toFixed(Number(this.quote.precision ?? 2));
                },
                totalChange() {
                    const original = this.$el.dataset.originalTotal;
                    if (!original || !this.quote || this.quote.shipping_quote_required) { return null; }
                    return Math.round((Number(this.quote.total) - Number(original)) * 100) / 100;
                },
                duplicate(group) { const index = this.groups.indexOf(group); this.groups.splice(index + 1, 0, { ...group, key: crypto.randomUUID() }); this.afterRowChange(); },
                remove(group) { this.groups = this.groups.filter(entry => entry.key !== group.key); this.afterRowChange(); },
                step(group, delta) { const max = group.mode === 'retail' ? 10000 : 100; group.count = Math.min(max, Math.max(1, Number(group.count || 1) + delta)); this.afterRowChange(); },
                afterRowChange() { this.$nextTick(() => { this.saveDraft(); this.schedulePreview(); }); },
                product(group) { return this.products.find(product => Number(product.id) === Number(group.product_id)) || {}; },
                reset(group) { group.variant_id = ''; group.color_id = ''; group.mode = this.product(group).mode === 'wholesale' ? 'wholesale' : 'retail'; this.quote = null; },
                retailSizes(group) {
                    const variants = this.product(group).variants || [];
                    const hasColors = (this.product(group).colors || []).length > 0;

                    return hasColors ? variants.filter(variant => Number(variant.color_id) === Number(group.color_id)) : variants;
                },
                colorHex(color) { return /^#[\da-f]{3,8}$/i.test(color?.hex_code || '') ? color.hex_code : '#e5e7eb'; },
                swatchStyle(color) { return { backgroundColor: color.swatch_image_url ? 'transparent' : this.colorHex(color), backgroundImage: color.swatch_image_url ? `url('${color.swatch_image_url}')` : 'none' }; },
                pickColor(group, color) { if (Number(group.color_id) !== Number(color.id)) { group.color_id = String(color.id); group.variant_id = ''; } this.afterRowChange(); },
                pickSize(group, variant) { group.variant_id = String(variant.id); this.afterRowChange(); },
                syncRetailColor(group) {
                    if (group.color_id || !group.variant_id) {
                        return;
                    }

                    const variant = (this.product(group).variants || []).find(item => Number(item.id) === Number(group.variant_id));
                    group.color_id = variant?.color_id ? String(variant.color_id) : '';
                },
                setMode(group, mode) { if (group.mode !== mode) { group.mode = mode; group.variant_id = ''; this.afterRowChange(); } },
                colorName(group) { return (this.product(group).colors || []).find(color => Number(color.id) === Number(group.color_id))?.name || ''; },
                packSize(group) {
                    const product = this.product(group);
                    const ratio = product.ratios?.[group.color_id] || {};
                    return Object.values(ratio).reduce((sum, qty) => sum + Number(qty), 0) * (product.multiplier || 1);
                },
                linePieces(group) { return group.mode === 'retail' ? Number(group.count || 0) : this.packSize(group) * Number(group.count || 0); },
                totalPieces() { return this.boxes.reduce((sum, box) => sum + this.boxPieces(box) * Number(box.pack_count || 1), 0) + this.groups.reduce((sum, group) => sum + (group.locked ? 0 : this.linePieces(group)), 0); },
                ratioShort(group) {
                    const product = this.product(group);
                    const ratio = product.ratios?.[group.color_id] || {};
                    const sizes = Object.entries(ratio).map(([size, qty]) => `${size}${qty * (product.multiplier || 1)}`).join(' ');
                    return `${sizes} · ${this.packSize(group)} pcs/box · ${this.linePieces(group)} pcs`;
                },
                shortStock() { return (this.quote?.availability || []).filter(stock => stock.required > stock.available); },
                hasProduct() { return this.groups.some(group => group.product_id) || this.boxes.some(box => this.boxPieces(box) > 0); },
                boxesReady() { return this.boxes.every(box => !this.boxError(box)); },
                isComplete(group) { return group.product_id && (group.mode === 'retail' ? group.variant_id : group.color_id) && Number(group.count) > 0; },
                ratio(group) {
                    const product = this.product(group);
                    const ratio = product.ratios?.[group.color_id] || {};
                    const multiplier = product.multiplier || 1;
                    const perBox = Object.values(ratio).reduce((sum, qty) => sum + Number(qty) * multiplier, 0);
                    const sizes = Object.entries(ratio).map(([size, qty]) => `${size}: ${qty * multiplier}`).join(', ');
                    return `${sizes} per box (${perBox} pcs) · ${perBox * Number(group.count || 0)} pcs total · Product minimum: ${product.minimum || 1} pieces`;
                },
                schedulePreview() {
                    clearTimeout(this.previewTimer);
                    this.previewTimer = setTimeout(() => { if ((this.groups.length || this.boxes.length) && this.groups.every(group => this.isComplete(group)) && this.boxesReady()) { this.preview(); } }, 600);
                },
                async preview() {
                    this.busy = true; this.error = '';
                    try {
                        const body = new FormData(this.form());
                        body.delete('_method');
                        const response = await fetch('{{ $editingOrder ? route('user.commerce.orders.edit-preview', $editingOrder) : route('user.commerce.orders.preview') }}', { method: 'POST', body, headers: { Accept: 'application/json' } });
                        const result = await response.json();
                        if (!response.ok) { throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message); }
                        this.quote = result.data;
                    } catch (error) { this.error = error.message; } finally { this.busy = false; }
                },
                readDraft() {
                    try {
                        const draft = JSON.parse(localStorage.getItem(this.draftKey) || 'null');
                        if (!draft || Date.now() - new Date(draft.saved_at).getTime() > draftMaxAgeMs) { localStorage.removeItem(this.draftKey); return null; }
                        return draft;
                    } catch (error) { return null; }
                },
                saveDraft() {
                    if (this.restoring) { return; }
                    const fields = {};
                    this.form().querySelectorAll('input[id], select[id], textarea[id]').forEach(input => { if (input.type !== 'checkbox') { fields[input.id] = input.value; } });
                    const hasContent = this.hasProduct() || Object.values(fields).some(value => value);
                    if (!hasContent) { return; }
                    const groups = this.groups.map(({ key, ...group }) => group);
                    const boxes = this.boxes.map(box => ({ key: box.key, name: box.name, template_id: box.template_id, pack_count: box.pack_count, items: this.boxItems(box) }));
                    localStorage.setItem(this.draftKey, JSON.stringify({ saved_at: new Date().toISOString(), fields, groups, boxes, same: this.sameAsCustomer, shipping: this.shippingMethodId }));
                    this.savedAt = new Date().toLocaleTimeString();
                },
                restoreDraft(draft) {
                    this.restoring = true;
                    this.restoredAt = new Date(draft.saved_at).toLocaleString();
                    this.sameAsCustomer = draft.same ?? true;
                    this.shippingMethodId = draft.shipping || '';
                    this.groups = (draft.groups || []).map(group => ({ ...group, count: Number(group.count || 1), key: crypto.randomUUID() }));
                    this.boxes = this.readBoxes(draft.boxes || []);
                    if (!this.groups.length && !this.boxes.length) { this.add(); }
                    this.$nextTick(() => {
                        requestAnimationFrame(() => {
                            'use strict';
                            Object.entries(draft.fields || {}).forEach(([id, value]) => { const input = this.field(id); if (input && !(input.name || '').startsWith('groups')) { input.value = value; } });
                            this.restoring = false;
                            this.schedulePreview();
                        });
                    });
                },
                discardDraft() { localStorage.removeItem(this.draftKey); this.restoredAt = ''; this.savedAt = ''; },
                clearForm() {
                    this.restoring = true;
                    this.discardDraft();
                    // Editing: go back to the order as it is saved instead of an empty form.
                    if (this.draftKey.startsWith('order-edit:')) { window.location.reload(); return; }
                    this.form().querySelectorAll('input[id], select[id], textarea[id]').forEach(input => { if (input.type !== 'checkbox' && input.type !== 'hidden') { input.value = ''; } });
                    this.sameAsCustomer = true;
                    this.shippingMethodId = '';
                    this.quote = null;
                    this.groups = [];
                    this.boxes = [];
                    this.add();
                    this.$nextTick(() => { this.restoring = false; });
                },
                submitting(event) {
                    const finalOrder = event?.submitter?.value === '0';
                    if (finalOrder && this.shortStock().length && !window.confirm('{{ __('Some sizes do not have enough stock. Save anyway?') }}')) {
                        event.preventDefault();
                        return;
                    }
                    if (finalOrder && (! this.boxesReady() || this.groups.some(group => group.product_id && ! this.isComplete(group)))) {
                        event.preventDefault();
                        this.showMissing = true;
                        return;
                    }
                    localStorage.removeItem(this.draftKey);
                },
            };
        }
    </script>
    @endpush
</x-layouts.user>
