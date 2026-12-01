@props(['value' => null])

{{-- Campo de CPF com máscara 000.000.000-00 (a validação real é feita no servidor). --}}
<input type="text" name="cpf" inputmode="numeric" autocomplete="off" maxlength="14" placeholder="000.000.000-00"
    value="{{ $value }}"
    x-data
    x-on:input="
        const d = $el.value.replace(/\D/g, '').slice(0, 11);
        let v = d.slice(0, 3);
        if (d.length > 3) v += '.' + d.slice(3, 6);
        if (d.length > 6) v += '.' + d.slice(6, 9);
        if (d.length > 9) v += '-' + d.slice(9, 11);
        $el.value = v;
    "
    {{ $attributes->merge(['class' => 'block rounded-2xl border border-white/10 bg-slate-950/80 px-4 py-3 text-slate-100 placeholder:text-slate-500 focus:border-amber-300 focus:ring-amber-300']) }}>
