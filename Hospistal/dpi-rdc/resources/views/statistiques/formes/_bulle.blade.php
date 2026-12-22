{{-- Une seule marque par graphique prend la tabulation ; les flèches vont aux autres. --}}
role="img" tabindex="{{ $premier ? 0 : -1 }}" aria-label="{{ \App\Support\Graphique::phrase($b) }}" data-bulle="{{ json_encode(array_diff_key($b, ['u' => 1]), JSON_UNESCAPED_UNICODE) }}" @isset($b['u']) data-lien="{{ $b['u'] }}" @endisset
