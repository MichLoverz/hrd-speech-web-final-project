{{-- How the candidate spoke (ADR-014). Description only: never part of any score. Blind like the AI draft. --}}
@if ($delivery['total'])
    @php
        $sec = fn (int $ms) => $ms >= 60_000 ? sprintf('%d:%02d', intdiv($ms, 60_000), intdiv($ms % 60_000, 1000)) : number_format($ms / 1000, 0).' s';
        $pct = fn (?float $r) => $r === null ? '–' : number_format($r * 100, 0).'%';
        $rows = collect($delivery['answers'])->map(fn ($r) => [
            'label' => 'P'.($questionIndex[$r['answer']->question_id] ?? '?'), 'title' => $r['answer']->question->text, 'm' => $r['metrics'],
        ]);
    @endphp
    <div class="sheet-section" id="cara-bicara">
        <h2 class="mb-2">Cara bicara kandidat <span class="text-pencil font-normal">— gambaran, bukan penilaian</span></h2>

        @if (! $canSeeAi)
            <div class="empty">Angka cara bicara tampil setelah Anda mengirim penilaian di atas, supaya tidak memengaruhi skor Komunikasi Anda.</div>
        @else
            <p class="text-sm text-ink-soft max-w-prose mb-4">
                Angka di bawah menggambarkan cara kandidat berbicara, bukan kualitas jawabannya. Logat, bahasa kedua, gugup, dan kondisi
                neurodivergen bisa mengubah angka ini tanpa ada hubungannya dengan kemampuan. Tidak dipakai untuk skor apa pun.
            </p>

            <div class="overflow-x-auto">
                <table class="ledger">
                    <thead>
                        <tr>
                            <th>Jawaban</th>
                            <th class="text-right">Waktu bicara</th>
                            <th class="text-right">Kata</th>
                            <th class="text-right whitespace-nowrap">Kata/menit</th>
                            <th class="text-right whitespace-nowrap">Jeda &gt; 2 s</th>
                            <th class="text-right whitespace-nowrap">Porsi jeda</th>
                            <th class="text-right whitespace-nowrap">Kata pengisi</th>
                            <th class="text-right">Pengulangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $r)
                            <tr>
                                <td title="{{ $r['title'] }}">{{ $r['label'] }} <span class="text-sm text-pencil">{{ Str::limit($r['title'], 40) }}</span></td>
                                <td class="text-right tabular-nums">{{ $sec($r['m']['speaking_ms']) }}</td>
                                <td class="text-right tabular-nums">{{ $r['m']['words'] }}</td>
                                <td class="text-right tabular-nums">{{ $r['m']['wpm'] ?? '–' }}</td>
                                <td class="text-right tabular-nums">{{ $r['m']['long_pauses'] }}</td>
                                <td class="text-right tabular-nums">{{ $pct($r['m']['pause_ratio']) }}</td>
                                <td class="text-right tabular-nums">{{ $r['m']['fillers'] }}</td>
                                <td class="text-right tabular-nums">{{ $r['m']['repetitions'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @php $t = $delivery['total']; @endphp
                    <tfoot>
                        <tr>
                            <td class="pt-3 font-semibold border-t border-ink">Seluruh wawancara</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $sec($t['speaking_ms']) }}</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $t['words'] }}</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink font-semibold">{{ $t['wpm'] ?? '–' }}</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $t['long_pauses'] }}</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $pct($t['pause_ratio']) }}</td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $t['fillers'] }} <span class="text-pencil text-sm">({{ number_format($t['fillers_per_100'], 1, ',', '.') }}/100 kata)</span></td>
                            <td class="pt-3 text-right tabular-nums border-t border-ink">{{ $t['repetitions'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <details class="mt-4 text-sm max-w-prose">
                <summary class="cursor-pointer text-ink-soft">Cara angka ini dihitung, dan batasnya</summary>
                <ul class="mt-2 list-disc pl-5 space-y-1 text-pencil">
                    <li>Hanya ucapan kandidat yang dihitung. Diam saat pewawancara berbicara adalah giliran bicara, bukan jeda.</li>
                    <li><span class="font-semibold">Kata/menit</span> = jumlah kata ÷ waktu bicara. Tidak ditampilkan kalau waktu bicara di bawah 10 detik, karena angkanya tidak bermakna.</li>
                    <li><span class="font-semibold">Porsi jeda</span> = total diam di antara potongan ucapan kandidat ÷ rentang jawabannya. Diam di bawah ±0,5 detik tidak terdeteksi.</li>
                    <li><span class="font-semibold">Kata pengisi</span> (eee, hmm, em, anu, …) adalah batas bawah: Whisper sering tidak menuliskannya.</li>
                    <li><span class="font-semibold">Pengulangan</span> = kata yang langsung diulang ("saya saya").</li>
                    <li>Dihitung dari teks ASR, bukan dari transkrip yang dikoreksi HRD, karena hanya teks ASR yang punya waktu.</li>
                </ul>
            </details>
        @endif
    </div>
@endif
