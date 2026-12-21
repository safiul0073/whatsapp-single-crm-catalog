<ul class="space-y-1 text-xs text-body" x-show="names.length" x-cloak>
    <template x-for="name in names" :key="name">
        <li class="flex items-center gap-1.5"><i class="ph ph-file"></i><span class="truncate" x-text="name"></span></li>
    </template>
</ul>
