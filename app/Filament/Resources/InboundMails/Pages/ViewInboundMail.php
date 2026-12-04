<?php

namespace App\Filament\Resources\InboundMails\Pages;

use App\Filament\Resources\InboundMails\InboundMailResource;
use Filament\Resources\Pages\ViewRecord;

class ViewInboundMail extends ViewRecord
{
    protected static string $resource = InboundMailResource::class;

    protected function getHeaderActions(): array
    {
        return [InboundMailResource::readBidAction(), InboundMailResource::readRangeAction(), InboundMailResource::readPriceAction()];
    }
}
