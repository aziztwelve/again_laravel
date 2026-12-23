<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'depth' => $this->depth,
            'parent_id' => $this->parent_id,

            'show_in_catalog_menu' => $this->show_in_catalog_menu,
            'show_as_home_banner' => $this->show_as_home_banner,
            'menu_order' => $this->menu_order,
            'home_banner_order' => $this->home_banner_order,
            'banner_image' => $this->banner_image,
            'is_new_product' => $this->is_new_product,
            'is_coming_soon' => $this->is_coming_soon,
            'banner_url' => $this->banner_image ? url('storage/' . $this->banner_image) : null,


            'desktop_url' => $this->banner_image_desktop ? url('storage/' . $this->banner_image_desktop) : null,
            'mobile_url'  => $this->banner_image_mobile ? url('storage/' . $this->banner_image_mobile) : null,


            'children' => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
