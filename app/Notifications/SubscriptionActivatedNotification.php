<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SubscriptionActivatedNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $until = $notifiable->access_expires_at?->timezone('America/Sao_Paulo')->format('d/m/Y');

        $mail = (new MailMessage)
            ->from('nao-responda@vencendoconcursos.com.br', 'Vencendo Concursos')
            ->subject('Sua assinatura da Plataforma Vencendo Concursos está ativa')
            ->greeting('Olá, '.$notifiable->name.'!')
            ->line('Sua assinatura foi ativada: você tem acesso a todos os cursos da Plataforma Vencendo Concursos.');

        if ($until !== null) {
            $mail->line("Acesso liberado até {$until}, renovado automaticamente a cada pagamento.");
        } else {
            $mail->line('Seu acesso é vitalício: não tem data para acabar.');
        }

        return $mail
            ->line('Você pode entrar com o e-mail e a senha que já usa na plataforma.')
            ->action('Acessar a plataforma', route('courses.mine'))
            ->line('Se você não reconhece esta compra, entre em contato com nossa equipe.')
            ->line('Bons estudos!')
            ->salutation('Equipe Vencendo Concursos');
    }
}
