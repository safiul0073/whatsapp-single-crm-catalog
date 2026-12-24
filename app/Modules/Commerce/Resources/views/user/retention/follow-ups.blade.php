<x-layouts.user :title="__('Follow-ups after delivery')">
    @php
        $canManage = auth()->user()?->can('commerce.customers.manage');
        $modes = ['message' => __('Send a message'), 'task' => __('Remind the team'), 'off' => __('Do nothing')];
        $channels = ['whatsapp' => __('WhatsApp'), 'email' => __('Email'), 'app' => __('Mobile app')];
        $states = ['working' => __('Sending'), 'sent' => __('Sent'), 'task' => __('Given to the team'), 'skipped' => __('Not sent')];
    @endphp
    <div class="space-y-5">
        @include('commerce::user.retention.partials.header', ['tab' => 'follow-ups', 'title' => __('Follow-ups after delivery'), 'intro' => __('Check back with customers 3 to 180 days after their order arrives.')])

        <form method="POST" action="{{ route('user.commerce.customers.follow-ups.update') }}" class="space-y-5">
            @csrf
            @method('PUT')
            <fieldset class="space-y-5" @disabled(! $canManage)>
                <section class="card space-y-4 p-4">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 class="text-base font-semibold text-title">{{ __('Send follow-ups') }}</h2>
                            <p class="mt-1 text-sm text-body">{{ __('Turning this on does not message customers whose day has already passed.') }}</p>
                        </div>
                        <x-forms.switch name="enabled" :checked="$settings->enabled" unchecked-value="0" :label="__('Send follow-ups')" />
                    </div>
                    <ul class="list-disc space-y-1 pl-5 text-sm text-body">
                        <li>{{ __('Days 3 and 7 ask about the order, so everyone gets them unless they said no.') }}</li>
                        <li>{{ __('From day 15 only customers who agreed to offers get a message.') }}</li>
                        <li>{{ __('From day 15 nothing is sent to someone who has ordered again.') }}</li>
                    </ul>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="form-label" for="first_channel">{{ __('Try this channel first') }}</label>
                            <select id="first_channel" name="first_channel" class="form-input">
                                @foreach($channels as $key => $label)
                                    <option value="{{ $key }}" @selected(old('first_channel', $settings->first_channel) === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-body">{{ __('If it cannot be used, the next one is tried. Each customer gets one message.') }}</p>
                        </div>
                        <div>
                            <label class="form-label" for="whatsapp_template_id">{{ __('WhatsApp marketing template') }}</label>
                            <select id="whatsapp_template_id" name="whatsapp_template_id" class="form-input">
                                <option value="">{{ __('None') }}</option>
                                @foreach($templates as $template)
                                    <option value="{{ $template->id }}" @selected((int) old('whatsapp_template_id', $settings->whatsapp_template_id) === $template->id)>{{ $template->name }} ({{ $template->language }})</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-body">{{ __('WhatsApp needs an approved template when the customer has not written in 24 hours. It must have one variable, which is filled with the message.') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start justify-between gap-4">
                        <p class="text-sm text-title">{{ __('Remind the team when a customer cannot be messaged') }}</p>
                        <x-forms.switch name="task_when_unreachable" :checked="$settings->task_when_unreachable" unchecked-value="0" :label="__('Remind the team when a customer cannot be messaged')" />
                    </div>
                </section>

                <section class="card overflow-hidden p-0" aria-labelledby="steps-heading">
                    <div class="border-b border-border-soft p-4">
                        <h2 id="steps-heading" class="text-base font-semibold text-title">{{ __('Messages') }}</h2>
                        <p class="mt-1 text-sm text-body">{{ __('You can use {name}, {order}, {products}, {store} and {link}.') }}</p>
                    </div>
                    <ul class="divide-y divide-border-soft">
                        @foreach($settings->allSteps() as $days => $step)
                            <li class="grid gap-3 p-4 md:grid-cols-[9rem_minmax(0,1fr)]">
                                <div class="space-y-2">
                                    <p class="text-sm font-semibold text-title">{{ __('Day :days', ['days' => $days]) }}</p>
                                    <select name="steps[{{ $days }}][mode]" class="form-input" aria-label="{{ __('What happens on day :days', ['days' => $days]) }}">
                                        @foreach($modes as $key => $label)
                                            <option value="{{ $key }}" @selected(old("steps.$days.mode", $step['mode']) === $key)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="space-y-2">
                                    <input type="text" name="steps[{{ $days }}][subject]" value="{{ old("steps.$days.subject", $step['subject']) }}" required maxlength="150" class="form-input" aria-label="{{ __('Title for day :days', ['days' => $days]) }}">
                                    <textarea name="steps[{{ $days }}][message]" rows="4" required maxlength="800" class="form-input" aria-label="{{ __('Message for day :days', ['days' => $days]) }}">{{ old("steps.$days.message", $step['message']) }}</textarea>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
                @if($canManage)
                    <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
                @endif
            </fieldset>
        </form>

        <section class="card overflow-hidden p-0" aria-labelledby="log-heading">
            <h2 id="log-heading" class="border-b border-border-soft p-4 text-base font-semibold text-title">{{ __('Recent follow-ups') }}</h2>
            <ul class="divide-y divide-border-soft">
                @forelse($log as $row)
                    <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 p-4 text-sm">
                        <span class="min-w-0">
                            <span class="font-medium text-title">{{ $row->contact?->name ?: __('Customer') }}</span>
                            <span class="text-body">{{ __('Day :days', ['days' => $row->days]) }} · {{ $row->order?->number }}</span>
                        </span>
                        <span class="text-body">
                            <span class="font-medium {{ $row->status === 'sent' ? 'text-success' : 'text-title' }}">{{ $states[$row->status] ?? $row->status }}</span>
                            {{ $row->channel ? $channels[$row->channel] : $row->reasonLabel() }} · {{ $row->created_at->diffForHumans() }}
                        </span>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-sm text-body">{{ __('Nothing sent yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $log->links() }}
    </div>
</x-layouts.user>
