<script setup>
import { ref, watch } from 'vue'
import axios from 'axios'

const props = defineProps({
    searchQuery: {
        type: String,
        required: true,
    },
    allowedCollections: {
        type: Array,
        default: () => [],
    },
})

const emit = defineEmits(['update:results', 'searching'])

const federatedResults = ref([])
const isFederatedSearching = ref(false)

const performFederatedSearch = async () => {
    if (!props.searchQuery || !props.allowedCollections.length) {
        federatedResults.value = []
        emit('update:results', [])
        return
    }

    isFederatedSearching.value = true
    emit('searching', true)

    try {
        const searches = []

        if (props.allowedCollections.includes('users')) {
            searches.push({
                collection: 'users',
                q: props.searchQuery,
                per_page: 5,
            })
        }

        if (props.allowedCollections.includes('financial_metrics')) {
            searches.push({
                collection: 'financial_metrics',
                q: props.searchQuery,
                per_page: 5,
            })
        }

        const searchResponse = await axios.post('/typesense/multi-search', { searches })

        const results = searchResponse.data?.results || []
        const combined = []

        searches.forEach((search, idx) => {
            const hits = results[idx]?.hits || []

            if (search.collection === 'users') {
                hits.forEach(hit => {
                    combined.push({
                        ...hit.document,
                        collection_name: 'users',
                        url: `/admin/users`,
                        displayTitle:
                            hit.highlights?.length > 0 && hit.highlights[0].field === 'name'
                                ? hit.highlights[0].snippet
                                : hit.document.name || 'User',
                        displaySubtitle: '',
                    })
                })
            } else if (search.collection === 'financial_metrics') {
                hits.forEach(hit => {
                    const category =
                        hit.highlights?.length > 0 && hit.highlights[0].field === 'category'
                            ? hit.highlights[0].snippet
                            : hit.document.category || 'Unknown'

                    const type =
                        hit.highlights?.length > 0 && hit.highlights[0].field === 'type'
                            ? hit.highlights[0].snippet
                            : hit.document.type || 'Unknown'

                    const amount = hit.document.amount
                        ? parseFloat(hit.document.amount).toLocaleString('en-US', {
                              minimumFractionDigits: 2,
                              maximumFractionDigits: 2,
                          })
                        : '0.00'

                    combined.push({
                        ...hit.document,
                        collection_name: 'financial_metrics',
                        url: `/admin/financial-metrics/${hit.document.id}`,
                        displayTitle: `${category} - ${type}`,
                        displaySubtitle: `Amount: $${amount}`,
                    })
                })
            }
        })

        federatedResults.value = combined
        emit('update:results', federatedResults.value)
    } catch {
        federatedResults.value = []
        emit('update:results', [])
    } finally {
        isFederatedSearching.value = false
        emit('searching', false)
    }
}

watch(
    () => props.searchQuery,
    () => {
        const timeoutId = setTimeout(() => {
            performFederatedSearch()
        }, 300)

        return () => clearTimeout(timeoutId)
    }
)
</script>

<template>
    <!-- This component handles federated search logic but doesn't render anything -->
</template>
