<?php

namespace App\Livewire;

use App\Models\Faq;
use Livewire\Component;

class FaqList extends Component
{
    public string $search = '';

    public function render()
    {
        $faqs = Faq::query()
            ->when($this->search !== '', function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->search).'%';
                $q->where(fn ($w) => $w->where('question', 'like', $term)->orWhere('answer', 'like', $term));
            })
            ->orderBy('id')
            ->get();

        return view('livewire.faq-list', ['faqs' => $faqs]);
    }
}
