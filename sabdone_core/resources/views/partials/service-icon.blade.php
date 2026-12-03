<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($icon)
        @case('flight')<path d="m7 27 14 2 11 11 4-2-7-13 9-5c3-2 2-6-2-5l-12 3L14 8l-4 1 5 12-8 3Z"/><path d="m4 34 8-2"/>@break
        @case('train')<rect x="11" y="5" width="26" height="32" rx="8"/><path d="M17 13h14M16 25h16M17 37l-4 6m18-6 4 6"/><circle cx="18" cy="31" r="1"/><circle cx="30" cy="31" r="1"/>@break
        @case('bus')<rect x="8" y="7" width="32" height="31" rx="6"/><path d="M13 14h22v12H13zM14 38l-3 5m23-5 3 5"/><circle cx="16" cy="32" r="2"/><circle cx="32" cy="32" r="2"/>@break
        @case('hotel')<path d="M8 40V10h20v30M28 20h12v20M8 40h34M14 17h4m4 0h1m-9 8h4m4 0h1m9 2h3m-3 7h3"/>@break
        @case('cab')<path d="m8 29 3-10a4 4 0 0 1 4-3h18a4 4 0 0 1 4 3l3 10v9H8zM11 29h26M16 38v4m16-4v4"/><circle cx="15" cy="34" r="2"/><circle cx="33" cy="34" r="2"/><path d="M18 10h12l-2 6h-8z"/>@break
        @case('package')<path d="m24 5 17 9v20l-17 9-17-9V14l17-9Z"/><path d="m7 14 17 10 17-10M24 24v19M16 9l17 10"/>@break
        @case('vip')<path d="m24 5 5 12 13 1-10 8 3 13-11-7-11 7 3-13-10-8 13-1 5-12Z"/><path d="M19 26h10"/>@break
        @case('live')<circle cx="24" cy="24" r="18"/><path d="m20 16 13 8-13 8V16Z"/><path d="M5 8 2 5m41 3 3-3"/>@break
        @case('arzi')<path d="M24 41S7 31 7 18a9 9 0 0 1 17-4 9 9 0 0 1 17 4c0 13-17 23-17 23Z"/><path d="M17 25h14m-7-7v14"/>@break
        @case('yatra')<path d="M7 39h34M12 39l7-21h6l6 21M20 18l4-9 4 9M12 27h6m12 0h6"/><circle cx="36" cy="13" r="5"/>@break
        @case('radar')<circle cx="24" cy="24" r="18"/><path d="M24 8v16l12 9M12 24a12 12 0 0 1 12-12"/><circle cx="24" cy="24" r="3"/>@break
        @case('offers')<path d="m7 24 17-17h14v14L21 38 7 24Z"/><circle cx="31" cy="14" r="2"/><path d="m18 27 8-8m-7 0h.1m8 8h.1"/>@break
    @endswitch
</svg>
