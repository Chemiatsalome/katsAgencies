<button {{ $attributes->merge(['type' => 'submit', 'class' => 'inline-flex items-center justify-center px-6 py-3 bg-gold text-navy-dark text-sm font-bold rounded-full shadow-sm hover:bg-gold-dark hover:text-white focus:outline-none focus:ring-2 focus:ring-gold focus:ring-offset-2 transition disabled:opacity-60 disabled:cursor-not-allowed']) }}>
    {{ $slot }}
</button>
