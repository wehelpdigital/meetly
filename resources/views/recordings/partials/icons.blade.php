{{--
    Lucide icons for markup the page scripts build (meet-recording.js,
    meet-recording-edit.js): <template id="ico-NAME">, cloned by their ico(name).
    $icons: the names the page needs.
--}}
<div hidden aria-hidden="true">
    @foreach ($icons as $icon)
        <template id="ico-{{ $icon }}"><x-dynamic-component :component="'lucide-' . $icon" class="mr-ico" /></template>
    @endforeach
</div>
