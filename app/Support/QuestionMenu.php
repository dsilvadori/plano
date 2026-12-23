<?php

namespace App\Support;

/** Submenus do banco de questões, usados na barra lateral e nas abas das páginas. */
class QuestionMenu
{
    /** @return array<int, array{label: string, route: string, active: bool}> */
    public static function items(): array
    {
        return array_map(fn (array $item): array => [
            'label' => $item[0],
            'route' => $item[1],
            'active' => request()->routeIs(...$item[2]),
        ], [
            ['Treinamento de Questões', 'questions.index', ['questions.*']],
            ['Criar Simulado', 'simulations.create', ['simulations.create']],
            ['Meus Simulados', 'simulations.index', ['simulations.index', 'simulations.show', 'simulations.result', 'simulations.run']],
            ['Simulados dos Professores', 'simulations.teachers', ['simulations.teachers']],
            ['Meus Cadernos', 'notebooks.index', ['notebooks.*']],
            ['Meu Desempenho', 'performance.index', ['performance.*']],
        ]);
    }

    public static function isOpen(): bool
    {
        return request()->routeIs('questions.*', 'simulations.*', 'notebooks.*', 'performance.*');
    }
}
