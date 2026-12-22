import {onBeforeUnmount, onMounted, ref} from 'vue';
import axios from 'axios';

export function useMapPolling(url, intervalMs, onData, options = {}) {
    const localChecksum = ref('');
    let intervalId = null;
    let isFetching = false;
    let pendingRestart = false;
    let seenDeployId = null;

    async function poll() {
        if (isFetching) {
            pendingRestart = true;
            return;
        }
        isFetching = true;
        pendingRestart = false;
        try {
            const response = await axios.get(url + localChecksum.value);
            if (response.data && localChecksum.value !== response.data?.checksum) {
                localChecksum.value = response.data.checksum;
                if (options.reloadOnDeploy && response.data.deploy_id !== undefined) {
                    if (seenDeployId === null) {
                        seenDeployId = response.data.deploy_id;
                    } else if (seenDeployId !== response.data.deploy_id) {
                        window.location.reload();
                        return;
                    }
                }
                onData(response.data);
            }
        } catch (error) {
            console.error('Polling error:', error);
        } finally {
            isFetching = false;
            if (pendingRestart) poll();
        }
    }

    function restart() {
        localChecksum.value = '';
        clearInterval(intervalId);
        poll();
        intervalId = setInterval(poll, intervalMs);
    }

    onMounted(() => {
        poll();
        intervalId = setInterval(poll, intervalMs);
    });

    onBeforeUnmount(() => clearInterval(intervalId));

    return {localChecksum, poll, restart};
}
