@props(['size' => 56, 'intro' => false])
<svg class="zx-mark{{ $intro ? ' zx-intro' : '' }}" style="--zx-mark-size:{{ (int) $size }}px" viewBox="0 0 100 100" aria-hidden="true" focusable="false">
    <circle class="zx-ring zx-r1" cx="50" cy="50" r="24"/>
    <circle class="zx-ring zx-r2" cx="50" cy="50" r="29"/>
    <circle class="zx-ring zx-r3" cx="50" cy="50" r="35"/>
    <circle class="zx-ring zx-r4" cx="50" cy="50" r="42"/>
    <circle class="zx-wave" cx="50" cy="50" r="42"/>
    <line class="zx-arm zx-a1" x1="50" y1="50" x2="33.03" y2="33.03" pathLength="1"/>
    <line class="zx-arm zx-a2" x1="50" y1="50" x2="79.7" y2="20.3" pathLength="1"/>
    <line class="zx-arm zx-a3" x1="50" y1="50" x2="70.5" y2="70.5" pathLength="1"/>
    <line class="zx-arm zx-a4" x1="50" y1="50" x2="25.25" y2="74.75" pathLength="1"/>
    <circle class="zx-node zx-n1" cx="33.03" cy="33.03" r="5.2"/>
    <circle class="zx-node zx-n2" cx="79.7" cy="20.3" r="5.2"/>
    <circle class="zx-node zx-n3" cx="70.5" cy="70.5" r="5.2"/>
    <circle class="zx-node zx-n4" cx="25.25" cy="74.75" r="5.2"/>
    <circle class="zx-core" cx="50" cy="50" r="9.2"/>
</svg>
