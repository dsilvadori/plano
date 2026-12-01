@props(['value' => null, 'name' => 'phone'])

{{-- Telefone/WhatsApp com máscara (00) 0000-0000 ou (00) 00000-0000 (a validação real é feita no servidor). --}}
<input type="tel" name="{{ $name }}" inputmode="numeric" autocomplete="tel-national" maxlength="15" placeholder="(00) 00000-0000"
    value="{{ $value }}"
    x-data
    x-on:input="
        const d = $el.value.replace(/\D/g, '').slice(0, 11);
        let v = d.length ? '(' + d.slice(0, 2) : '';
        // Fixo (10 dígitos): (00) 0000-0000; celular (11 dígitos): (00) 00000-0000.
        const split = d.length === 11 ? 7 : 6;
        if (d.length > 2) v += ') ' + d.slice(2, split);
        if (d.length > split) v += '-' + d.slice(split, 11);
        $el.value = v;
    "
    {{ $attributes->merge(['class' => 'block rounded-2xl border border-white/10 bg-slate-950/80 px-4 py-3 text-slate-100 placeholder:text-slate-500 focus:border-amber-300 focus:ring-amber-300']) }}>
