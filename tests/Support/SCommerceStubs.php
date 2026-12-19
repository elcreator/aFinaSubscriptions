<?php

/**
 * The few sCommerce classes the period order writer touches, as far as it uses them; the real package needs
 * PHP 8.4. Loaded by the sCommerce tests only.
 */

namespace Seiger\sCommerce\Models {
    use Illuminate\Database\Eloquent\Model;

    class sOrder extends Model
    {
        public const ORDER_STATUS_NEW = 1;
        public const PAYMENT_STATUS_PENDING = 0;

        /** Columns a test drops to see the writer without them. */
        public static array $missing = [];

        protected $table = 's_orders';
        protected $casts = ['user_info' => 'array', 'delivery_info' => 'array', 'payment_info' => 'array', 'products' => 'array', 'history' => 'array',
            'meta' => 'array', 'totals' => 'array'];

        public function hasOptionalColumn(string $column): bool
        {
            return !in_array($column, self::$missing, true);
        }
    }
}

namespace Seiger\sCommerce\Services {
    class OrderTaxes
    {
        /** @var list<array{0: mixed, 1: string}> */
        public static array $calls = [];

        public static function apply($order, string $context): void
        {
            self::$calls[] = [$order->identifier, $context];
        }
    }

    class OrderReferenceGenerator
    {
        public function generate(int $id): string
        {
            return 'SUB-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        }
    }
}

namespace {
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    function afsubOrdersTable(): void
    {
        Schema::create('s_orders', static function (Blueprint $t) {
            $t->id();
            $t->string('identifier')->unique();
            $t->string('reference')->nullable();
            $t->unsignedInteger('user_id')->default(0);
            foreach (['user_info', 'delivery_info', 'payment_info', 'products', 'history', 'meta', 'totals'] as $json) {
                $t->text($json)->nullable();
            }
            $t->decimal('cost', 12, 2)->default(0);
            $t->string('currency', 3);
            $t->unsignedSmallInteger('status');
            $t->unsignedSmallInteger('payment_status');
            $t->string('lang', 10)->default('base');
            $t->timestamps();
        });
    }
}
