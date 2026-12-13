<?php

declare(strict_types=1);

class url_shippo_webhook
{
    public function routes()
    {
        return [
            [
                'pattern' => '#^shippo/webhook$#',
                'page' => 'shippo_webhook',
                'params' => '',
                'options' => [
                    'redirect' => false,
                ],
            ],
        ];
    }
}
