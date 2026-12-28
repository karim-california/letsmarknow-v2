<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('organization_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();
            $table->unique(['organization_id', 'user_id']);
        });

        Schema::create('spaces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('icon')->nullable();
            $table->string('color')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_starred')->default(false);
            $table->string('visibility')->default('private');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'position']);
        });

        Schema::create('collections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('space_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->string('color')->default('#6366f1');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_starred')->default(false);
            $table->string('default_view_mode')->default('list');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['space_id', 'position']);
        });

        Schema::create('groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('space_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('collection_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('color')->default('#6366f1');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_starred')->default(false);
            $table->boolean('is_hidden')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['collection_id', 'position']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('space_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('collection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->string('title');
            $table->text('url');
            $table->string('domain')->default('');
            $table->text('description')->nullable();
            $table->text('favicon_url')->nullable();
            $table->string('color')->default('#6366f1');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_starred')->default(false);
            $table->string('source')->default('manual');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['collection_id', 'position']);
            $table->index(['group_id', 'position']);
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->string('color')->default('#6366f1');
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamps();
            $table->unique(['organization_id', 'slug']);
        });

        Schema::create('item_tags', function (Blueprint $table) {
            $table->foreignUuid('item_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('tag_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['item_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_tags');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('items');
        Schema::dropIfExists('groups');
        Schema::dropIfExists('collections');
        Schema::dropIfExists('spaces');
        Schema::dropIfExists('organization_members');
        Schema::dropIfExists('organizations');
    }
};
