<?php

namespace Tests\Feature\Shares;

use App\Models\Setting;
use App\Models\Share;

class LockedShareTest extends ShareTestCase
{
  public function test_a_locked_share_hides_the_details_chosen_for_it(): void
  {
    $share = $this->lockedShare($this->makeUser(), ['files', 'stats', 'message', 'sender', 'name']);

    $this->getJson("/api/shares/{$share->long_id}")
      ->assertOk()
      ->assertJsonPath('data.share.locked', true)
      ->assertJsonPath('data.share.hidden', ['files', 'stats', 'message', 'sender', 'name'])
      ->assertJsonMissingPath('data.share.name')
      ->assertJsonMissingPath('data.share.description')
      ->assertJsonMissingPath('data.share.size')
      ->assertJsonMissingPath('data.share.file_count')
      ->assertJsonMissingPath('data.share.user')
      ->assertJsonMissingPath('data.share.files');
  }

  public function test_details_not_chosen_still_show_while_locked(): void
  {
    $share = $this->lockedShare($this->makeUser(), ['files']);

    $this->getJson("/api/shares/{$share->long_id}")
      ->assertOk()
      ->assertJsonPath('data.share.locked', true)
      ->assertJsonPath('data.share.name', 'Holiday photos')
      ->assertJsonPath('data.share.file_count', 2)
      ->assertJsonMissingPath('data.share.files')
      ->assertJsonPath('data.share.hidden', ['files']);
  }

  public function test_a_file_list_shown_while_locked_holds_nothing_a_download_needs(): void
  {
    $share = $this->lockedShare($this->makeUser(), []);

    $files = $this->getJson("/api/shares/{$share->long_id}")
      ->assertOk()
      ->assertJsonCount(2, 'data.share.files')
      ->json('data.share.files');

    $this->assertSame(['name', 'size', 'type', 'full_path'], array_keys($files[0]));
    $this->get("/api/shares/{$share->long_id}/download/file/one.txt")->assertStatus(401);
  }

  public function test_a_share_from_before_the_choice_existed_hides_everything(): void
  {
    $share = $this->lockedShare($this->makeUser(), null);

    $this->getJson("/api/shares/{$share->long_id}")
      ->assertOk()
      ->assertJsonMissingPath('data.share.name')
      ->assertJsonMissingPath('data.share.files');
  }

  public function test_a_share_without_a_password_hides_nothing(): void
  {
    $share = $this->makeShare($this->makeUser(), ['locked_hidden' => ['files', 'name']]);

    $this->getJson("/api/shares/{$share->long_id}")
      ->assertOk()
      ->assertJsonPath('data.share.name', 'Holiday photos')
      ->assertJsonCount(2, 'data.share.files')
      ->assertJsonMissingPath('data.share.locked');
  }

  public function test_the_right_password_unlocks_and_is_remembered(): void
  {
    $share = $this->lockedShare($this->makeUser(), ['files', 'name']);

    $response = $this->readWithPassword($share, 'open-sesame')
      ->assertOk()
      ->assertJsonPath('data.share.name', 'Holiday photos')
      ->assertJsonCount(2, 'data.share.files')
      ->assertCookie('share_unlock_' . $share->id, null, false);
    $this->flushHeaders();

    $cookie = $response->getCookie('share_unlock_' . $share->id, false);
    $this->assertTrue($cookie->isHttpOnly());
    $this->assertEqualsWithDelta($share->expires_at->getTimestamp(), $cookie->getExpiresTime(), 120);

    // the cookie now stands in for the password everywhere
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $this->getJson("/api/shares/{$share->long_id}")
      ->assertJsonMissingPath('data.share.locked')
      ->assertJsonCount(2, 'data.share.files');
    $this->get("/api/shares/{$share->long_id}/download")
      ->assertOk()
      ->assertDownload('Holiday photos.zip');
    $this->get("/api/shares/{$share->long_id}/download/file/one.txt")->assertOk();
  }

  public function test_a_wrong_or_forged_unlock_is_refused(): void
  {
    $share = $this->lockedShare($this->makeUser(), ['files']);

    $this->readWithPassword($share, 'nope')
      ->assertStatus(401)
      ->assertCookieMissing('share_unlock_' . $share->id);
    $this->flushHeaders();

    $this->withCredentials()->withUnencryptedCookie('share_unlock_' . $share->id, str_repeat('a', 64));
    $this->getJson("/api/shares/{$share->long_id}")
      ->assertJsonPath('data.share.locked', true)
      ->assertJsonMissingPath('data.share.files');
    $this->get("/api/shares/{$share->long_id}/download/file/one.txt")->assertStatus(401);
    $this->get("/api/shares/{$share->long_id}/download")
      ->assertRedirect("/shares/{$share->long_id}?error=password_required");
  }

  public function test_one_shares_unlock_does_not_open_another(): void
  {
    $owner = $this->makeUser();
    $first = $this->lockedShare($owner, ['files']);
    $second = $this->lockedShare($owner, ['files']);

    $cookie = $this->readWithPassword($first, 'open-sesame')->getCookie('share_unlock_' . $first->id, false);
    $this->flushHeaders();

    $this->withCredentials()->withUnencryptedCookie('share_unlock_' . $second->id, $cookie->getValue());
    $this->getJson("/api/shares/{$second->long_id}")->assertJsonPath('data.share.locked', true);
  }

  public function test_new_shares_take_the_hidden_details_from_the_system_defaults(): void
  {
    Setting::where('key', 'like', 'locked_hidden_default_%')->update(['value' => 'false']);
    Setting::where('key', 'locked_hidden_default_files')->update(['value' => 'true']);
    Setting::where('key', 'locked_hidden_default_name')->update(['value' => 'true']);

    $this->assertSame(['files', 'name'], Share::defaultLockedHidden());
  }

  public function test_share_listings_never_include_the_password_hash(): void
  {
    $owner = $this->makeUser();
    $this->lockedShare($owner);

    $this->actingAs($owner)
      ->getJson('/api/shares?show_deleted=false')
      ->assertOk()
      ->assertJsonPath('data.shares.0.password_protected', true)
      ->assertJsonMissingPath('data.shares.0.password');
  }
}
