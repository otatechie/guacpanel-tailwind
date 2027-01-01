<script setup>
import Button from '@/Components/Button.vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import Auth from '@js/Layouts/Auth.vue'

defineOptions({
    layout: Auth,
})

const props = defineProps({
    restoreUrl: {
        type: String,
        required: true,
    },
})

const form = useForm({})

const submit = () => {
    form.post(props.restoreUrl)
}
</script>

<template>
    <Head title="Restore account" />

    <div class="w-full" role="main">
        <header>
            <h1 class="text-foreground text-xl font-semibold">Restore your account</h1>
            <p class="text-muted-foreground mt-1.5 text-sm">
                Confirm below to reactivate your account and return to sign in.
            </p>
        </header>

        <form class="mt-6 space-y-4" @submit.prevent="submit">
            <Button
                variant="primary"
                class="w-full"
                type="submit"
                :disabled="form.processing"
                :aria-busy="form.processing">
                {{ form.processing ? 'Restoring...' : 'Restore account' }}
            </Button>
        </form>

        <p class="text-muted-foreground mt-8 text-center text-sm">
            Changed your mind?
            <Link :href="route('login')" class="text-primary font-medium hover:underline">
                Back to sign in
            </Link>
        </p>
    </div>
</template>
