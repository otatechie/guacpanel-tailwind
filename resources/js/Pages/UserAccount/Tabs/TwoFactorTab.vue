<script setup>
import Button from '@/Components/Button.vue'
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { CopyIcon } from '@lucide/vue'
import Modal from '@js/Components/Notifications/Modal.vue'
import Alert from '@js/Components/Notifications/Alert.vue'
import Badge from '@js/Components/Badge.vue'
import FormInput from '@js/Components/Forms/FormInput.vue'

const props = defineProps({
    user: { type: Object, required: true },
    qrCodeSvg: { type: String, default: null },
    recoveryCodes: { type: Array, default: () => [] },
    twoFactorSecretsLocked: { type: Boolean, default: false },
    twoFactorEnabled: { type: Boolean, default: false },
    /* Off where a page title already names this section, so the two views do not
       stack the same words twice. */
    showHeading: { type: Boolean, default: true },
})

const showDisableModal = ref(false)
const showRegenerateModal = ref(false)
const copied = ref(false)
const enableForm = useForm({})
const confirmForm = useForm({ code: '' })
const regenerateForm = useForm({})
const disableForm = useForm({})

const isTwoFactorEnabled = computed(() => Boolean(props.user?.two_factor_enabled))
const isTwoFactorConfirmed = computed(() => Boolean(props.user?.two_factor_confirmed))
const qrCodeDataUri = computed(() =>
    props.qrCodeSvg ? `data:image/svg+xml;charset=utf-8,${encodeURIComponent(props.qrCodeSvg)}` : ''
)

const enableTwoFactor = () => enableForm.post(route('two-factor.enable'), { preserveScroll: true })
const confirmTwoFactor = () =>
    confirmForm.post(route('two-factor.confirm'), {
        preserveScroll: true,
        onSuccess: () => confirmForm.reset(),
    })
/* Regenerating voids the codes the user may have printed and put in a drawer,
   and nothing on screen says so until they are already gone. */
const regenerateCodes = () =>
    regenerateForm.post(route('two-factor.recovery-codes'), {
        preserveScroll: true,
        onSuccess: () => {
            showRegenerateModal.value = false
        },
    })
const disableTwoFactor = () =>
    disableForm.delete(route('two-factor.disable'), {
        preserveScroll: true,
        onSuccess: () => {
            showDisableModal.value = false
        },
    })

const copyAllCodes = async () => {
    const text = props.recoveryCodes.join('\n')
    await navigator.clipboard.writeText(text)
    copied.value = true
    setTimeout(() => {
        copied.value = false
    }, 2000)
}
</script>

<template>
    <section class="space-y-5">
        <div>
            <div v-if="showHeading" class="flex items-center gap-2">
                <h2 class="text-foreground text-base font-medium">Two-factor authentication</h2>
                <Badge dot :variant="isTwoFactorEnabled ? 'success' : 'neutral'">
                    {{ isTwoFactorEnabled ? (isTwoFactorConfirmed ? 'On' : 'Pending') : 'Off' }}
                </Badge>
            </div>
            <p class="text-muted-foreground text-sm" :class="showHeading ? 'mt-1' : ''">
                Ask for a code from your authenticator app when you sign in.
            </p>
        </div>

        <Alert v-if="!twoFactorEnabled" type="info">
            Two-factor authentication is disabled by your administrator.
        </Alert>

        <!-- Not enabled yet -->
        <template v-if="!isTwoFactorEnabled">
            <Button
                variant="primary"
                size="sm"
                @click="enableTwoFactor"
                :disabled="enableForm.processing || !twoFactorEnabled"
                :aria-busy="enableForm.processing">
                {{ enableForm.processing ? 'Enabling...' : 'Enable two-factor' }}
            </Button>
        </template>

        <!-- Enabled: setup + recovery codes -->
        <template v-else>
            <Alert v-if="twoFactorSecretsLocked" type="info">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <span>Confirm your password to view your QR code and recovery codes.</span>
                    <Button
                        :as="Link"
                        :href="route('password.confirm')"
                        variant="secondary"
                        size="xs">
                        Confirm password
                    </Button>
                </div>
            </Alert>

            <!-- QR code -->
            <div v-if="qrCodeDataUri">
                <h3 class="text-foreground text-sm font-medium">Scan QR code</h3>
                <p class="text-muted-foreground mt-1 text-sm">
                    Open your authenticator app and scan this code. Without one yet, get Ente for
                    <a
                        href="https://apps.apple.com/us/app/ente-authenticator/id6444121398"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="link">
                        iOS
                    </a>
                    or
                    <a
                        href="https://play.google.com/store/apps/details?id=io.ente.auth"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="link">
                        Android
                    </a>
                    .
                </p>
                <div class="border-border mt-3 inline-block rounded-lg border bg-white p-3">
                    <img
                        :src="qrCodeDataUri"
                        alt="Two-factor authentication QR code"
                        class="h-44 w-44" />
                </div>
            </div>

            <!-- Confirm setup -->
            <form
                v-if="!isTwoFactorConfirmed"
                class="border-border max-w-xs space-y-3 border-t pt-5"
                @submit.prevent="confirmTwoFactor">
                <h3 class="text-foreground text-sm font-medium">Confirm authenticator app</h3>
                <p class="text-muted-foreground text-sm">
                    Enter the 6-digit code from your authenticator app to finish setup.
                </p>
                <FormInput
                    id="two-factor-confirm-code"
                    v-model="confirmForm.code"
                    label="Verification code"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    required
                    :error="confirmForm.errors.code" />
                <Button
                    variant="primary"
                    size="sm"
                    type="submit"
                    :disabled="confirmForm.processing">
                    {{ confirmForm.processing ? 'Confirming...' : 'Confirm' }}
                </Button>
            </form>

            <!-- Recovery codes -->
            <div v-if="recoveryCodes.length" class="border-border border-t pt-5">
                <h3 class="text-foreground text-sm font-medium">Recovery codes</h3>
                <p class="text-muted-foreground mt-1 text-sm">
                    Save these codes somewhere safe. Each can only be used once.
                </p>

                <div class="border-border bg-muted mt-3 rounded-lg border">
                    <div class="columns-2 gap-0 px-4 py-3 sm:columns-3">
                        <p
                            v-for="code in recoveryCodes"
                            :key="code"
                            class="text-foreground py-1 font-mono text-sm tabular-nums select-all">
                            {{ code }}
                        </p>
                    </div>
                    <div
                        class="border-border flex items-center justify-between border-t px-4 py-2.5">
                        <button
                            type="button"
                            class="text-foreground hover:text-primary inline-flex items-center gap-1.5 text-sm font-medium transition-colors"
                            @click="copyAllCodes">
                            <CopyIcon class="h-4 w-4" />
                            {{ copied ? 'Copied!' : 'Copy all' }}
                        </button>
                        <Button variant="secondary" size="sm" @click="showRegenerateModal = true">
                            Regenerate
                        </Button>
                    </div>
                </div>
            </div>

            <!-- Disable -->
            <div class="border-border border-t pt-5">
                <h3 class="text-foreground text-sm font-medium">Disable two-factor</h3>
                <p class="text-muted-foreground mt-1 text-sm">
                    This removes 2FA protection from your account.
                </p>
                <Button variant="danger" size="sm" class="mt-3" @click="showDisableModal = true">
                    Disable
                </Button>
            </div>
        </template>
    </section>

    <Modal :show="showRegenerateModal" @close="showRegenerateModal = false" size="sm">
        <template #title>Regenerate recovery codes</template>
        <template #default>
            <p class="text-muted-foreground text-sm">
                The codes you have now stop working, including any you saved or printed. You will
                need to store the new set.
            </p>
        </template>
        <template #footer>
            <div class="flex justify-end gap-3">
                <Button variant="secondary" size="sm" @click="showRegenerateModal = false">
                    Cancel
                </Button>
                <Button
                    variant="danger"
                    size="sm"
                    :disabled="regenerateForm.processing"
                    @click="regenerateCodes">
                    {{ regenerateForm.processing ? 'Generating...' : 'Regenerate codes' }}
                </Button>
            </div>
        </template>
    </Modal>

    <Modal :show="showDisableModal" @close="showDisableModal = false" size="sm">
        <template #title>Disable two-factor</template>
        <template #default>
            <p class="text-muted-foreground text-sm">
                This immediately removes 2FA from your account. You can re-enable it later.
            </p>
        </template>
        <template #footer>
            <div class="flex justify-end gap-3">
                <Button variant="secondary" size="sm" @click="showDisableModal = false">
                    Cancel
                </Button>
                <Button
                    variant="danger"
                    size="sm"
                    :disabled="disableForm.processing"
                    @click="disableTwoFactor">
                    {{ disableForm.processing ? 'Disabling...' : 'Disable' }}
                </Button>
            </div>
        </template>
    </Modal>
</template>
