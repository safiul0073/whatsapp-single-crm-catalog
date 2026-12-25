<?php

use App\Modules\NotificationTemplates\Channels\StoreFcmChannel;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use Illuminate\Notifications\AnonymousNotifiable;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\MulticastSendReport;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

it('resolves the fcm channel without global firebase credentials', function (): void {
    config(['firebase.projects.app.credentials' => null]);

    expect(app(FcmChannel::class))->toBeInstanceOf(StoreFcmChannel::class);
});

it('sends through the client the message brings', function (): void {
    config(['firebase.projects.app.credentials' => null]);

    $client = Mockery::mock(Messaging::class);
    $client->shouldReceive('sendMulticast')->once()->with(Mockery::type(FcmMessage::class), ['token-1'])
        ->andReturn(MulticastSendReport::withItems([]));

    $notification = new class('Hi', 'There', [], 1) extends MobileAlert
    {
        public ?Messaging $client = null;

        public function toFcm(object $notifiable): FcmMessage
        {
            return FcmMessage::create()->notification(FcmNotification::create()->title($this->title))->usingClient($this->client);
        }
    };
    $notification->client = $client;

    $reports = app(FcmChannel::class)->send((new AnonymousNotifiable)->route('fcm', 'token-1'), $notification);

    expect($reports)->toHaveCount(1);
});
