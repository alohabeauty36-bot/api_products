<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Thông báo cho khách: viết ở trang quản trị, app nhận trong config của /me. */
class NoticeTest extends TestCase
{
    private function save(array $items)
    {
        return $this->withHeaders($this->adminHeaders())->putJson('/v1/admin/notices', ['items' => $items]);
    }

    public function test_thong_bao_theo_goi_va_ngay_an(): void
    {
        $this->travelTo('2026-12-22 10:00:00');
        $this->account();
        $this->account('vip', 'vip');
        $saved = $this->save([
            ['text' => 'Bảo trì máy chủ tối nay', 'level' => 'warn', 'target' => 'all', 'until' => '2026-12-23'],
            ['text' => 'Kho có trà gừng mới', 'level' => 'info', 'target' => 'vip', 'until' => null],
            ['text' => 'Đã qua', 'level' => 'info', 'target' => 'all', 'until' => '2026-12-21'],
        ])->assertOk();
        $this->assertSame([1, 2, 3], array_column($saved->json('items'), 'id'));
        $this->assertSame([false, false, true], array_column($saved->json('items'), 'expired'));

        $thuong = $this->login()->json('config');
        $this->assertSame([['id' => 1, 'text' => 'Bảo trì máy chủ tối nay', 'level' => 'warn']], $thuong['notices']);
        $vip = $this->login('vip', 'may-2')->json('config.notices');
        $this->assertSame([1, 2], array_column($vip, 'id'));

        $this->travelTo('2026-12-24 08:00:00');
        $this->assertSame([], $this->login()->json('config.notices'));
    }

    public function test_sua_chu_thi_thanh_thong_bao_moi_va_doi_phien_ban(): void
    {
        $this->account();
        $first = $this->login()->json('config');
        $this->assertSame([], $first['notices']);
        $this->save([['text' => 'A', 'level' => 'info', 'target' => 'all']])->assertOk();
        $second = $this->login()->json('config');
        $this->assertNotSame($first['version'], $second['version'], 'Có thông báo mới thì máy khách biết là chưa nhận');

        $this->save([['id' => 1, 'text' => 'A', 'level' => 'warn', 'target' => 'all']])->assertJsonPath('items.0.id', 1);   // đổi mức: giữ id
        $this->save([['id' => 1, 'text' => 'B', 'level' => 'warn', 'target' => 'all']])->assertJsonPath('items.0.id', 2);   // đổi chữ: id mới
        $this->save([])->assertJsonPath('items', []);
    }

    public function test_thong_bao_sai(): void
    {
        $this->assertApiError($this->save([['text' => '', 'level' => 'info', 'target' => 'all']]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->save([['text' => 'x', 'level' => 'do', 'target' => 'all']]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->save(array_fill(0, 11, ['text' => 'x', 'level' => 'info', 'target' => 'all'])), 422, 'INVALID_INPUT');
    }
}
