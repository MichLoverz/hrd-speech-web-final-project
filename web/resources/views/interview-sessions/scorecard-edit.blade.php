{{-- HRD review of the AI draft. The model's own version stays visible next to every field. --}}
@php
    $fmt = fn ($v) => $v === null ? 'tidak dinilai' : \App\Support\ScoreScale::format((float) $v).'/10';
@endphp

<x-page :title="'Sunting kartu skor: '.$session->candidate->name" :subtitle="$session->candidate->jobOpening->title" :back="route('interview-sessions.show', $session).'#kartu-skor'" back-label="Kembali ke sesi">
    <div class="sheet-section">
        <p class="max-w-prose text-sm text-ink-soft">
            Ubah apa pun yang menurut Anda tidak tepat. Versi asli dari AI tetap disimpan dan ditampilkan di bawah setiap isian,
            supaya terlihat apa yang diubah. Menyimpan <span class="font-semibold">belum</span> menyetujui; setujui dari halaman sesi.
        </p>
        <p class="max-w-prose text-sm text-pencil mt-2">Bukti kutipan tidak bisa diubah di sini: kutipan harus tetap sama persis dengan transkrip.</p>
    </div>

    <form method="POST" action="{{ route('scorecard.update', $session) }}" class="sheet-section max-w-prose">
        @csrf @method('PUT')

        <div class="field">
            <label for="overall_summary" class="field-label">Ringkasan</label>
            <textarea id="overall_summary" name="overall_summary" rows="4" class="field-textarea">{{ old('overall_summary', $result->overall_summary) }}</textarea>
            @if (trim((string) $result->overall_summary) !== $result->aiSummary())
                <p class="mt-1 text-xs text-pencil"><span class="font-semibold">Versi AI:</span> {{ $result->aiSummary() }}</p>
            @endif
            @error('overall_summary')<span class="field-error">{{ $message }}</span>@enderror
        </div>

        @foreach ($result->scores->sortBy(fn ($s) => $s->criterion->id) as $score)
            @php
                $now = $score->currentValues();
                $ai = \App\Models\Score::normalize($score->ai_original ?? $now);
                $key = "scores.{$score->id}";
                $current = old("$key.score", $score->score);
            @endphp
            <fieldset class="scorecard-item space-y-4">
                <legend class="flex flex-wrap items-baseline gap-2">
                    <h3 class="inline">{{ $score->criterion->name }}</h3>
                    <span class="text-sm text-pencil">×{{ $score->criterion->weight }}</span>
                    @if ($score->edited_by_human)<span class="status status-warn">diubah</span>@endif
                </legend>

                <div>
                    <label for="score-{{ $score->id }}" class="field-label">Skor</label>
                    <div class="flex items-center gap-2">
                        <select id="score-{{ $score->id }}" name="scores[{{ $score->id }}][score]" class="field-select w-40 tabular-nums">
                            <option value="" @selected($current === null || $current === '')>tidak dinilai</option>
                            @foreach (\App\Support\ScoreScale::values() as $v)
                                <option value="{{ $v }}" @selected($current !== null && $current !== '' && abs((float) $current - $v) < 0.01)>{{ \App\Support\ScoreScale::format($v) }}</option>
                            @endforeach
                        </select>
                        <span class="text-sm text-pencil">/10 · versi AI: {{ $fmt($ai['score']) }}</span>
                    </div>
                    @error("$key.score")<span class="field-error">{{ $message }}</span>@enderror
                </div>

                <div>
                    <label for="rationale-{{ $score->id }}" class="field-label">Alasan</label>
                    <textarea id="rationale-{{ $score->id }}" name="scores[{{ $score->id }}][rationale]" rows="3" class="field-textarea">{{ old("$key.rationale", $score->rationale) }}</textarea>
                    @if ($now['rationale'] !== $ai['rationale'])
                        <p class="mt-1 text-xs text-pencil"><span class="font-semibold">Versi AI:</span> {{ $ai['rationale'] ?: '—' }}</p>
                    @endif
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['strengths' => 'Kekuatan', 'weaknesses' => 'Kelemahan'] as $field => $label)
                        <div>
                            <label for="{{ $field }}-{{ $score->id }}" class="field-label">{{ $label }} <span class="font-normal text-pencil">(satu poin per baris)</span></label>
                            <textarea id="{{ $field }}-{{ $score->id }}" name="scores[{{ $score->id }}][{{ $field }}]" rows="4" class="field-textarea text-sm">{{ old("$key.$field", implode("\n", $score->$field ?? [])) }}</textarea>
                            @if ($now[$field] !== $ai[$field])
                                <p class="mt-1 text-xs text-pencil"><span class="font-semibold">Versi AI:</span> {{ $ai[$field] ? implode(' · ', $ai[$field]) : '—' }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        <div class="mt-8 flex flex-wrap items-center gap-3">
            <button type="submit" class="btn-primary">Simpan perubahan</button>
            <a href="{{ route('interview-sessions.show', $session) }}#kartu-skor" class="btn-quiet">Batal</a>
        </div>
    </form>
</x-page>
