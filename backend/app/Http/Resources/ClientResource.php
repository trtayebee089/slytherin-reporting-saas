<?php

namespace App\Http\Resources;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Client */
class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Client $client */
        $client = $this->resource;

        return [
            'id' => $client->slug,
            'name' => $client->name,
            'marketplaces' => $client->marketplaceCodes(),
            'timezone' => $client->timezone,
        ];
    }
}
